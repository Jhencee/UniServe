<?php
namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\{Cache, DB, Mail, Schema};

/**
 * Read-only mail delivery diagnostic. Prints configuration shape, never values of
 * credentials, and sends no message. With --smtp it opens an SMTP session
 * (connect, STARTTLS, authenticate) and closes it without sending.
 */
class DiagnoseMail extends Command
{
    protected $signature = 'mail:diagnose {--smtp : Also test connect, STARTTLS and authentication without sending}';
    protected $description = 'Report mail, queue and scheduler delivery state without sending email or printing secrets';

    public function handle(): int
    {
        $smtp = (array) config('mail.mailers.smtp');
        $password = (string) ($smtp['password'] ?? '');
        $heartbeat = function (string $key): ?string { try { return Cache::get($key); } catch (\Throwable) { return null; } };
        $count = fn (string $table) => Schema::hasTable($table) ? DB::table($table)->count() : null;
        $report = [
            'environment' => app()->environment(),
            'configCached' => app()->configurationIsCached(),
            'mailer' => config('mail.default'),
            'smtp' => [
                'host' => $smtp['host'] ?? null, 'port' => isset($smtp['port']) ? (int) $smtp['port'] : null,
                'scheme' => $smtp['scheme'] ?? null, 'urlSet' => !empty($smtp['url']), 'timeout' => $smtp['timeout'] ?? null,
                'usernameSet' => !empty($smtp['username']), 'passwordSet' => $password !== '',
            ],
            'fromAddressSet' => (bool) config('mail.from.address'),
            'queueConnection' => config('queue.default'),
            'cacheStore' => config('cache.default'),
            'schedulerHeartbeat' => $heartbeat('system:scheduler-heartbeat'),
            'workerHeartbeat' => $heartbeat('system:worker-heartbeat'),
            'jobsPending' => $count('jobs'),
            'jobsPendingMail' => Schema::hasTable('jobs') ? DB::table('jobs')->where('queue', 'mail-verification')->count() : null,
            'oldestPendingJob' => Schema::hasTable('jobs') ? DB::table('jobs')->min('created_at') : null,
            'failedJobs' => $count('failed_jobs'),
            'outbox' => Schema::hasTable('notification_outbox') ? DB::table('notification_outbox')->select('status')->selectRaw('COUNT(*) AS total')->groupBy('status')->pluck('total', 'status') : null,
            'outboxLastSentAt' => Schema::hasTable('notification_outbox') ? DB::table('notification_outbox')->where('status', 'sent')->max('sent_at') : null,
            // Historical transports may have stored raw SMTP exception text in last_error.
            // Report only that a failure detail exists; never print the stored text, which can
            // contain recipient addresses, server names, or provider diagnostics.
            'outboxRecentErrors' => Schema::hasTable('notification_outbox') ? DB::table('notification_outbox')->whereNotNull('last_error')->orderByDesc('updated_at')->limit(5)->get(['kind', 'status', 'updated_at'])->map(static fn ($row) => ['kind' => $row->kind, 'status' => $row->status, 'hasErrorDetail' => true, 'updatedAt' => $row->updated_at]) : [],
        ];
        if (is_numeric($report['oldestPendingJob'])) $report['oldestPendingJob'] = date(DATE_ATOM, (int) $report['oldestPendingJob']);
        if ($this->option('smtp')) {
            $started = microtime(true);
            try {
                $transport = Mail::mailer('smtp')->getSymfonyTransport();
                $transport->start();
                $transport->stop();
                $report['smtpHandshake'] = ['result' => 'authenticated', 'seconds' => round(microtime(true) - $started, 2)];
            } catch (\Throwable $e) {
                // Exception messages can echo addresses or server text; report the class and code only.
                $report['smtpHandshake'] = ['result' => 'failed', 'exception' => get_class($e), 'code' => (int) $e->getCode(), 'seconds' => round(microtime(true) - $started, 2)];
            }
        }
        $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return self::SUCCESS;
    }
}
