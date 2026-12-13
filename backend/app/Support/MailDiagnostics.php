<?php
namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * Safe mail-delivery diagnostics written to stderr so they appear in the hosting
 * platform's runtime logs. Never logs recipients, subjects, bodies, codes, tokens
 * or exception messages (which can contain addresses); only the exception class
 * and its numeric SMTP/transport code.
 */
final class MailDiagnostics
{
    public static function failure(string $source, array $context, \Throwable $exception): void
    {
        try {
            Log::channel('stderr')->warning('mail.delivery_failure', array_intersect_key($context, array_flip(['kind', 'status', 'job', 'queue', 'attempts'])) + [
                'source' => $source,
                'exception' => get_class($exception),
                'code' => (int) $exception->getCode(),
                'mailer' => config('mail.default'),
                'queueConnection' => config('queue.default'),
            ]);
        } catch (\Throwable) {
            // Diagnostics must never interrupt delivery handling.
        }
    }
}
