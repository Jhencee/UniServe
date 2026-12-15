<?php
namespace App\Support;

use Illuminate\Validation\ValidationException;

final class VisitorEmailPolicy
{
    public const GMAIL_FORMAT_MESSAGE = 'Enter a valid Gmail address: letters, numbers and periods only, without a period at the start or end, and no two periods in a row.';

    public static function allows(string $visitorType, string $email): bool
    {
        $email = strtolower(trim($email));
        $domain = substr(strrchr($email, '@') ?: '', 1);
        if ($domain === 'gmail.com' && ! self::validGmail($email)) return false;
        return $visitorType === 'Student'
            ? in_array($domain, ['gmail.com', 'iskolarngbayan.pup.edu.ph'], true)
            : ($visitorType === 'Guest' && $domain === 'gmail.com');
    }

    /**
     * Gmail usernames contain only letters, numbers and periods (up to 30 characters), do not start or
     * end with a period and never contain two periods in a row. An optional "+tag" is delivered by Gmail.
     */
    public static function validGmail(string $email): bool
    {
        $email = strtolower(trim($email));
        if (! preg_match('/^([a-z0-9.]{1,30})(\+[a-z0-9._-]{1,40})?@gmail\.com$/', $email, $match)) return false;
        $local = $match[1];
        return $local[0] !== '.' && substr($local, -1) !== '.' && ! str_contains($local, '..');
    }

    private static function gmailFormatError(?string $email): ?string
    {
        if ($email === null) return null;
        $email = strtolower(trim($email));
        return str_ends_with($email, '@gmail.com') && ! self::validGmail($email) ? self::GMAIL_FORMAT_MESSAGE : null;
    }

    public static function assertAllowed(string $visitorType, ?string $email): void
    {
        if ($email === null || trim($email) === '') return;
        if (self::allows($visitorType, $email)) return;
        if ($format = self::gmailFormatError($email)) throw ValidationException::withMessages(['email' => $format]);

        $message = $visitorType === 'Student'
            ? 'Students may use a @gmail.com or @iskolarngbayan.pup.edu.ph email address.'
            : 'Guests may use a @gmail.com email address.';
        throw ValidationException::withMessages(['email' => $message]);
    }

    public static function assertAllowedForHistory(?string $email): void
    {
        if ($email === null || trim($email) === '') return;
        if (self::allows('Student', $email)) return;
        if ($format = self::gmailFormatError($email)) throw ValidationException::withMessages(['email' => $format]);
        throw ValidationException::withMessages(['email' => 'Use a @gmail.com address, or a @iskolarngbayan.pup.edu.ph address if you are a student.']);
    }
}
