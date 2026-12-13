<?php
namespace App\Support;

use Illuminate\Validation\ValidationException;

final class VisitorEmailPolicy
{
    public static function allows(string $visitorType, string $email): bool
    {
        $domain = strtolower(substr(strrchr(strtolower(trim($email)), '@') ?: '', 1));
        return $visitorType === 'Student'
            ? in_array($domain, ['gmail.com', 'iskolarngbayan.pup.edu.ph'], true)
            : ($visitorType === 'Guest' && $domain === 'gmail.com');
    }

    public static function assertAllowed(string $visitorType, ?string $email): void
    {
        if ($email === null || trim($email) === '') return;
        if (self::allows($visitorType, $email)) return;

        $message = $visitorType === 'Student'
            ? 'Students may use a @gmail.com or @iskolarngbayan.pup.edu.ph email address.'
            : 'Guests may use a @gmail.com email address.';
        throw ValidationException::withMessages(['email' => $message]);
    }

    public static function assertAllowedForHistory(?string $email): void
    {
        if ($email === null || trim($email) === '') return;
        if (self::allows('Student', $email)) return;
        throw ValidationException::withMessages(['email' => 'Use a @gmail.com address, or a @iskolarngbayan.pup.edu.ph address if you are a student.']);
    }
}
