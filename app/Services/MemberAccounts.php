<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\Employee;
use App\Models\Member;
use App\Models\User;
use App\Rules\NotGuessable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Member portal accounts. A member signs in with their NIT/NIP as both the
 * login and the password; members cannot change it. Library staff have one
 * account for both portals: their staff account, with its own password.
 */
class MemberAccounts
{
    /** Cost for the NIT/NIP passwords; the hash is upgraded on the first sign-in. */
    private const STARTING_ROUNDS = 10;

    /** Creates the member's account, or gives an existing one its NIT/NIP back as the password. */
    public function resetToNumber(Member $member): User
    {
        // A NIP is no secret, and this account opens the staff portal.
        throw_if($member->user?->isStaff(), \LogicException::class, 'Akun petugas tidak memakai NIP sebagai kata sandi.');

        return DB::transaction(function () use ($member) {
            $user = $member->user ?? new User;
            $user->forceFill([
                'name' => $member->name,
                'email' => $user->exists ? $user->email : $this->emailFor($member),
                'role' => UserRole::Pemustaka,
                'password' => $this->startingHash($member),
            ])->saveQuietly();

            if ($member->user_id !== $user->id) {
                $member->update(['user_id' => $user->id]);
            }
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $member->device()->delete();

            return $user;
        });
    }

    /**
     * Library staff are members too, with their NIP as the member number. A
     * member record marked inactive is made active again, a blocked one is
     * left as it is.
     */
    public function forEmployee(Employee $employee): Member
    {
        $member = Member::firstOrNew(['member_number' => $employee->nip]);

        if (! $member->exists) {
            $member->fill(['name' => $employee->name, 'type' => 'Tendik', 'study_program' => 'Tendik', 'status' => 'Aktif'])->save();
        } elseif ($member->status === 'Nonaktif') {
            $member->update(['status' => 'Aktif']);
        }

        if ($member->user_id === null) {
            $employee->user && ! $employee->user->member
                ? $member->update(['user_id' => $employee->user_id])
                : $this->resetToNumber($member);
        }

        return $member;
    }

    /**
     * Puts the member record behind the staff account, so one sign-in opens
     * both portals. Visits and loans hang on the member record and stay. The
     * separate member account is closed, not deleted. A staff account still
     * on its starting password has to choose a new one.
     *
     * @return string what was done
     */
    public function mergeStaff(Employee $employee): string
    {
        $user = $employee->user;
        if (! $user) {
            return 'dilewati: belum punya akun staf';
        }

        $member = Member::firstWhere('member_number', $employee->nip);
        $old = $member?->user;
        if (($user->member && ! $user->member->is($member)) || ($old && ! $old->is($user) && $old->isStaff())) {
            return 'dilewati: tersambung ke data lain, periksa manual';
        }

        return DB::transaction(function () use ($employee, $user, $member, $old) {
            $merged = $member && $old?->is($user);
            if (! $member) {
                $member = $this->forEmployee($employee);
            } elseif (! $merged) {
                $member->update(['user_id' => $user->id]);
                $old && $this->close($old);
            }

            $user->setRelation('member', $member);
            foreach (NotGuessable::guesses($user) as $guess) {
                if (Hash::check($guess, $user->password)) {
                    $user->forceFill(['must_change_password' => true])->save();
                    break;
                }
            }

            return $merged ? 'sudah satu akun' : "digabung dengan data pemustaka #{$member->id}";
        });
    }

    /** Nobody can sign in to this account or reset its password any more. */
    private function close(User $user): void
    {
        DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        DB::table('sessions')->where('user_id', $user->id)->delete();
        $user->forceFill([
            'email' => "nonaktif.{$user->id}@anggota.invalid",
            'password' => Str::random(60),
            'remember_token' => Str::random(60),
        ])->save();
    }

    /**
     * Accounts for every member without one, in batches.
     *
     * @param  callable(int): void  $progress  called with the number made so far
     */
    public function activateAll(bool $dryRun = false, ?callable $progress = null): int
    {
        $made = 0;
        Member::whereNull('user_id')->orderBy('id')->chunkById(200, function ($members) use ($dryRun, $progress, &$made) {
            if ($dryRun) {
                $made += $members->count();

                return;
            }

            DB::transaction(function () use ($members, &$made) {
                $now = now();
                $taken = User::whereIn('email', $members->pluck('email')->filter())->pluck('email')->flip();
                $rows = $members->mapWithKeys(fn (Member $m) => [$m->id => [
                    'name' => $m->name,
                    'email' => $this->emailFor($m, $taken->has($m->email ?? '')),
                    'role' => UserRole::Pemustaka->value,
                    'password' => $this->startingHash($m),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]]);
                User::insert($rows->values()->all());

                $ids = User::whereIn('email', $rows->pluck('email'))->pluck('id', 'email');
                foreach ($rows as $memberId => $row) {
                    Member::whereKey($memberId)->update(['user_id' => $ids[$row['email']]]);
                }
                $made += $rows->count();
            });
            $progress && $progress($made);
        });

        return $made;
    }

    /**
     * The member's own address when it is free, so "forgot password" can
     * reach them; otherwise one that only identifies the account.
     */
    private function emailFor(Member $member, ?bool $taken = null): string
    {
        $own = Str::lower(trim((string) $member->email));
        $taken ??= $own !== '' && User::where('email', $own)->exists();

        if ($own !== '' && filter_var($own, FILTER_VALIDATE_EMAIL) && ! $taken) {
            return $own;
        }

        return Str::slug($member->member_number).'.'.$member->id.'@anggota.invalid';
    }

    private function startingHash(Member $member): string
    {
        return Hash::make($member->member_number, ['rounds' => min(self::STARTING_ROUNDS, (int) config('hashing.bcrypt.rounds'))]);
    }
}
