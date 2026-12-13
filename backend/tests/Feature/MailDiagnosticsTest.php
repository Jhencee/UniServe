<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\{Artisan, Cache, DB};

uses(DatabaseTransactions::class);
beforeEach(fn () => \Tests\Support\LegacySchema::create());

// Mail delivery diagnostics must be visible in host logs without exposing credentials,
// recipients, verification codes or message content. No real SMTP server is contacted:
// the transport points at a closed local port.

function mailDiagnosticsLog(): string {
    $path = storage_path('logs/mail-diagnostics-test.log');
    @unlink($path);
    config(['logging.channels.stderr' => ['driver' => 'single', 'path' => $path, 'level' => 'debug']]);
    app('log')->forgetChannel('stderr');
    return $path;
}

function unreachableSmtp(): void {
    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1, 'mail.mailers.smtp.timeout' => 2,
        'mail.mailers.smtp.username' => 'diagnostic-user@example.test', 'mail.mailers.smtp.password' => 'DiagnosticSecret987']);
    app('mail.manager')->forgetMailers();
}

it('reports mail configuration shape and delivery state without printing credentials', function () {
    unreachableSmtp();
    DB::table('notification_outbox')->insert(['visit_id' => 'VIS-DIAGNOSTIC', 'recipient' => 'private-recipient@example.test', 'subject' => 'Private subject', 'body' => 'Private body', 'scheduled_at' => now(), 'send_at' => now(), 'status' => 'failed', 'kind' => 'request-received', 'dedup_key' => hash('sha256', 'diagnostic-error'), 'actor_id' => 'system', 'attempts' => 1, 'last_error' => 'SMTP host mail.private.example rejected private-recipient@example.test', 'created_at' => now(), 'updated_at' => now()]);
    $exit = Artisan::call('mail:diagnose');
    $output = Artisan::output();
    expect($exit)->toBe(0);
    $report = json_decode($output, true);
    expect($report['smtp'])->toMatchArray(['host' => '127.0.0.1', 'port' => 1, 'usernameSet' => true, 'passwordSet' => true])
        ->and($report['smtp'])->not->toHaveKey('passwordLength')->not->toHaveKey('passwordHasWhitespace')
        ->and($report)->toHaveKeys(['queueConnection', 'schedulerHeartbeat', 'workerHeartbeat', 'jobsPending', 'failedJobs', 'outbox', 'outboxLastSentAt'])
        ->and($report['outboxRecentErrors'][0])->toMatchArray(['kind' => 'request-received', 'status' => 'failed', 'hasErrorDetail' => true])
        ->and($report)->not->toHaveKey('smtpHandshake')
        ->and($output)->not->toContain('DiagnosticSecret987')->not->toContain('diagnostic-user@example.test')
        ->not->toContain('private-recipient@example.test')->not->toContain('mail.private.example')->not->toContain('Private subject')->not->toContain('Private body');
});

it('reports a failed SMTP handshake by exception class only and sends nothing', function () {
    unreachableSmtp();
    Artisan::call('mail:diagnose', ['--smtp' => true]);
    $output = Artisan::output();
    $report = json_decode($output, true);
    expect($report['smtpHandshake']['result'])->toBe('failed')
        ->and($report['smtpHandshake']['exception'])->toContain('TransportException')
        ->and($report['smtpHandshake'])->not->toHaveKey('message')
        ->and($output)->not->toContain('DiagnosticSecret987')->not->toContain('diagnostic-user@example.test');
});

it('logs a failed verification email job to stderr without the recipient or the code', function () {
    $log = mailDiagnosticsLog();
    unreachableSmtp();
    config(['queue.default' => 'sync']);
    Cache::put('history-code:diagnostic-challenge', ['expiresAt' => time() + 300], 300);
    try {
        \App\Jobs\SendVerificationCode::dispatch('diagnostic-challenge', 'applicant.private@example.test', '482915');
    } catch (\Throwable $e) {
        // The sync driver rethrows the transport failure; the log entry is what is under test.
    }
    $written = (string) @file_get_contents($log);
    expect($written)->toContain('mail.delivery_failure')->toContain('"source":"queue"')->toContain('SendVerificationCode')->toContain('"queueConnection":"sync"')->toContain('TransportException')
        ->not->toContain('applicant.private@example.test')->not->toContain('482915')->not->toContain('DiagnosticSecret987')->not->toContain('diagnostic-user@example.test');
    // The job's own failure handling still runs: the verification challenge is withdrawn and audited.
    expect(Cache::get('history-code:diagnostic-challenge'))->toBeNull()
        ->and(DB::table('system_audit')->where('action', 'Verification email delivery failed')->count())->toBe(1);
    @unlink($log);
});

it('logs failed outbox deliveries to stderr by kind and status only', function () {
    $log = mailDiagnosticsLog();
    unreachableSmtp();
    \App\Support\MailDiagnostics::failure('outbox', ['kind' => 'reminder', 'status' => 'pending', 'recipient' => 'leak@example.test', 'body' => 'Private body'], new \Symfony\Component\Mailer\Exception\TransportException('Connection could not be established with host "127.0.0.1:1" for leak@example.test', 0));
    $written = (string) @file_get_contents($log);
    expect($written)->toContain('"kind":"reminder"')->toContain('"status":"pending"')->toContain('"source":"outbox"')
        ->not->toContain('leak@example.test')->not->toContain('Private body')->not->toContain('Connection could not be established');
    @unlink($log);
});
