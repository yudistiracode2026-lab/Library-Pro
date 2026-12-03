<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Services\MemberAccounts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class MergeStaffAccounts extends Command
{
    protected $signature = 'petugas:gabung-akun {--coba : Laporkan saja, tanpa menyimpan}';

    protected $description = 'Menyatukan akun staf dan akun pemustaka tenaga perpustakaan (satu NIP, satu kata sandi)';

    public function handle(MemberAccounts $accounts): int
    {
        DB::beginTransaction();
        $rows = Employee::with('user')->orderBy('id')->get()->map(function (Employee $employee) use ($accounts) {
            $result = $accounts->mergeStaff($employee);

            return [$employee->name, $result, $employee->user?->must_change_password ? 'ya' : 'tidak'];
        });
        $this->option('coba') ? DB::rollBack() : DB::commit();

        $this->table(['Petugas', 'Hasil', 'Wajib ganti sandi'], $rows);
        $this->info($this->option('coba') ? 'Uji coba: tidak ada yang disimpan.' : 'Tersimpan.');

        return self::SUCCESS;
    }
}
