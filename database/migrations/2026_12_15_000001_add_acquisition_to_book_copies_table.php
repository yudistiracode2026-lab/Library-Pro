<?php

use App\Support\MasterOptions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Copies of one title can come from different sources (bought, then
     * donated), as the old catalogue already had. Each copy keeps its own
     * acquisition and donor; existing ones are read from the code on their
     * label ("19P15952", "21SM19280"), or take the title's.
     */
    public function up(): void
    {
        Schema::table('book_copies', function (Blueprint $table) {
            $table->string('acquisition', 60)->nullable()->after('status')->index();
            $table->string('donor')->nullable()->after('acquisition');
        });

        $byCode = array_flip(array_filter(MasterOptions::ACQUISITION_CODES));

        DB::table('book_copies')->join('books', 'books.id', '=', 'book_copies.book_id')
            ->select('book_copies.id', 'book_copies.code', 'books.acquisition', 'books.donor')
            ->orderBy('book_copies.id')
            ->chunk(2000, function ($copies) use ($byCode) {
                $groups = [];
                foreach ($copies as $c) {
                    $letters = preg_match('/^\d{2}([a-z]{1,4})\d+[a-z]?$/i', $c->code, $m) ? strtoupper($m[1]) : null;
                    $acquisition = $byCode[$letters] ?? $c->acquisition;
                    $donor = $acquisition === $c->acquisition && MasterOptions::isDonation($acquisition) ? $c->donor : null;
                    $groups[$acquisition."\0".$donor][] = $c->id;
                }
                foreach ($groups as $key => $ids) {
                    [$acquisition, $donor] = explode("\0", $key);
                    DB::table('book_copies')->whereIn('id', $ids)->update(['acquisition' => $acquisition, 'donor' => $donor === '' ? null : $donor]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('book_copies', function (Blueprint $table) {
            $table->dropIndex(['acquisition']);
            $table->dropColumn(['acquisition', 'donor']);
        });
    }
};
