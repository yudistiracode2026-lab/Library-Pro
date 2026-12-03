<?php

namespace App\Rules;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A staff password others can guess is refused: the NIP, or a part of the
 * name followed by 123, as the starting passwords were.
 */
class NotGuessable implements ValidationRule
{
    public function __construct(private User $user) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($this->user->isStaff() && in_array(mb_strtolower((string) $value), self::guesses($this->user), true)) {
            $fail('Kata sandi ini mudah ditebak. Jangan pakai NIP atau nama diikuti 123.');
        }
    }

    /**
     * @return list<string>
     */
    public static function guesses(User $user): array
    {
        $names = preg_split('/[^\p{L}]+/u', mb_strtolower($user->name.' '.$user->employee?->name), -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_unique(array_filter([
            $user->employee?->nip,
            $user->member?->member_number,
            ...array_map(fn (string $name) => $name.'123', array_filter($names, fn (string $name) => mb_strlen($name) > 2)),
        ])));
    }
}
