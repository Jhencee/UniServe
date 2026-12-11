<?php
namespace App\Support;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Seven-day UniServe bearer link, limited to one completed visitor transaction. */
final class FeedbackLink
{
    public static function issue(string $queueId, array $queue): string
    {
        $claims = [
            'purpose' => 'visitor-feedback',
            'queueId' => $queueId,
            'rootQueueId' => FeedbackEligibility::rootQueueId($queue, $queueId),
            'emailHash' => EmailIndex::key(strtolower(trim((string) ($queue['email'] ?? '')))),
            'expires' => now()->addDays((int) config('feedback.email_link_days', 7))->timestamp,
        ];
        return Crypt::encryptString(json_encode($claims, JSON_THROW_ON_ERROR));
    }

    public static function claims(string $token, object $row, array $queue): array
    {
        $claims = self::open($token);
        $rootId = FeedbackEligibility::rootQueueId($queue, $row->id);
        abort_unless(($claims['purpose'] ?? null) === 'visitor-feedback'
            && ($claims['queueId'] ?? null) === $row->id
            && ($claims['rootQueueId'] ?? null) === $rootId
            && is_string($claims['emailHash'] ?? null)
            && hash_equals(EmailIndex::key(strtolower(trim((string) ($queue['email'] ?? '')))), $claims['emailHash'])
            && (int) ($claims['expires'] ?? 0) > now()->timestamp,
            401, 'This feedback link is invalid or expired.');
        return $claims;
    }

    public static function open(string $token): array
    {
        try { $claims = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR); }
        catch (\Throwable $exception) { abort(401, 'This feedback link is invalid or expired.'); }
        abort_unless(is_array($claims) && ($claims['purpose'] ?? null) === 'visitor-feedback'
            && (int) ($claims['expires'] ?? 0) > now()->timestamp,
            401, 'This feedback link is invalid or expired.');
        return $claims;
    }

    public static function visitorUrl(string $token): ?string
    {
        $configured = trim((string) config('services.uniserve.login_url'));
        if ($configured === '') return null;
        $parts = parse_url($configured);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) return null;
        $hostName = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if (in_array($hostName, ['localhost', '127.0.0.1', '::1'], true)) return null;
        $path = $parts['path'] ?? '/';
        if (preg_match('~/Landing/landing\.html$~i', $path)) $path = preg_replace('~/Landing/landing\.html$~i', '/User/user.html', $path);
        elseif (!preg_match('~/User/user\.html$~i', $path)) {
            $path = rtrim($path, '/').'/User/user.html';
        }
        $url = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').$path.(isset($parts['query']) ? '?'.$parts['query'] : '');
        // URL fragments are not sent in HTTP requests or referrer headers. The visitor
        // page clears it immediately after extracting the bearer token.
        return $url.'#'.http_build_query(['feedback_token' => $token], '', '&', PHP_QUERY_RFC3986);
    }
}
