<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Http\Controllers\Staf\DashboardController;
use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Loan;
use App\Models\Member;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** One title is entered once; every further copy is only a copy, with its own source. */
class BookCopiesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 10:00');
        $this->actingAs(User::factory()->create(['role' => UserRole::PengolahData]));
    }

    private function entry(array $overrides = []): Book
    {
        $this->post(route('staf.buku.store'), [
            'type' => 'fisik', 'title' => 'Hukum Agraria Indonesia', 'authors' => ['Boedi Harsono'], 'publisher' => 'Djambatan',
            'year' => 2008, 'isbn' => '979-428-001-2', 'language' => 'Indonesia', 'ddc_class' => '300', 'collection_type' => 'Buku teks',
            'acquisition' => 'Pembelian', 'call_number' => '346.04 HAR h', 'rack_id' => null, 'copies' => 1, ...$overrides,
        ])->assertSessionHasNoErrors();

        return Book::latest('id')->firstOrFail();
    }

    public function test_copies_are_added_to_a_title_with_their_own_source_and_labels()
    {
        $book = $this->entry(['inventory_start' => 23001]);

        $this->post(route('staf.buku.copies', $book), ['count' => 2, 'acquisition' => 'Sumbangan mahasiswa', 'donor' => 'Taruna D4'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('newCopies', ['book' => $book->id, 'codes' => ['26SM23002', '26SM23003']]);

        $copies = $book->copies()->orderBy('id')->get();
        $this->assertSame(['26P23001', '26SM23002', '26SM23003'], $copies->pluck('code')->all());
        $this->assertSame(['Pembelian', 'Sumbangan mahasiswa', 'Sumbangan mahasiswa'], $copies->pluck('acquisition')->all());
        $this->assertSame([null, 'Taruna D4', 'Taruna D4'], $copies->pluck('donor')->all());
        $this->assertSame('Pembelian', $book->fresh()->acquisition, 'the title keeps its own source');
        $this->assertSame(1, Book::count());

        // A purchase names no donor, and a used number is refused.
        $this->post(route('staf.buku.copies', $book), ['count' => 1, 'acquisition' => 'Pembelian', 'donor' => 'Diabaikan', 'inventory_start' => 23010]);
        $this->assertNull(BookCopy::where('code', '26P23010')->value('donor'));
        $this->post(route('staf.buku.copies', $book), ['count' => 1, 'acquisition' => 'Pembelian', 'inventory_start' => 23002])->assertSessionHasErrors('inventory_start');

        // Labels for just the new copies.
        $this->get(route('staf.buku.labels', ['kode' => ['26SM23002', '26SM23003']]))
            ->assertInertia(fn (Assert $page) => $page->where('labels.0.code', '26SM23002')->has('labels', 2));
    }

    public function test_the_list_and_export_show_every_source_of_the_copies()
    {
        $book = $this->entry();
        $this->post(route('staf.buku.copies', $book), ['count' => 4, 'acquisition' => 'Sumbangan mahasiswa', 'donor' => 'Taruna D4']);

        $this->get(route('staf.buku'))->assertInertia(fn (Assert $page) => $page
            ->where('records.data.0.sources', [
                ['acquisition' => 'Sumbangan mahasiswa', 'count' => 4, 'donors' => ['Taruna D4']],
                ['acquisition' => 'Pembelian', 'count' => 1, 'donors' => []],
            ]));

        $csv = $this->get(route('staf.buku.export'))->streamedContent();
        $this->assertStringContainsString('"Sumbangan mahasiswa (4); Pembelian (1)";"Taruna D4"', $csv);
    }

    public function test_each_copy_is_corrected_on_its_own_and_its_code_follows()
    {
        $book = $this->entry(['copies' => 2, 'inventory_start' => 23001]);
        [$first, $second] = $book->copies()->orderBy('id')->get()->all();

        $this->getJson(route('staf.buku.copies.index', $book))->assertOk()
            ->assertJsonPath('0.code', '26P23001')->assertJsonPath('0.inventory', 23001)->assertJsonPath('0.year', 2026)->assertJsonPath('0.acquisition', 'Pembelian');

        // A donated copy bought in 2025 with another inventory number: the code follows.
        $this->patch(route('staf.buku.copies.update', $second), ['inventory' => 22988, 'year' => 2025, 'acquisition' => 'Sumbangan mahasiswa', 'donor' => 'Taruna D4'])
            ->assertSessionHasNoErrors();
        $this->assertSame(['25SM22988', 'Sumbangan mahasiswa', 'Taruna D4'], [$second->fresh()->code, $second->fresh()->acquisition, $second->fresh()->donor]);

        // A number already used in the running series, or the very same code, is refused.
        $this->patch(route('staf.buku.copies.update', $first), ['inventory' => 22988, 'year' => 2026, 'acquisition' => 'Pembelian'])->assertSessionHasErrors('inventory');
        $this->assertSame('26P23001', $first->fresh()->code);
    }

    public function test_an_old_code_stays_when_only_the_donor_is_corrected()
    {
        $book = $this->entry();
        $old = $book->copies()->create(['code' => '00PP1278', 'status' => BookCopy::AVAILABLE, 'acquisition' => 'Sumbangan luar']);

        $this->patch(route('staf.buku.copies.update', $old), ['inventory' => 1278, 'year' => 2000, 'acquisition' => 'Sumbangan luar', 'donor' => 'Kementerian ATR/BPN'])
            ->assertSessionHasNoErrors();

        $this->assertSame(['00PP1278', 'Kementerian ATR/BPN'], [$old->fresh()->code, $old->fresh()->donor]);
    }

    public function test_a_copy_with_loans_is_not_deleted_and_editing_the_title_keeps_its_copies()
    {
        $book = $this->entry(['copies' => 3]);
        [$lent, $spare] = $book->copies()->orderBy('id')->get()->all();
        $member = Member::create(['member_number' => '20220311', 'name' => 'Annisa', 'type' => 'Mahasiswa', 'study_program' => 'D4 Pertanahan', 'status' => 'Aktif']);
        Loan::create(['member_id' => $member->id, 'book_copy_id' => $lent->id, 'loaned_at' => now()->subDays(20), 'due_at' => now()->subDays(13), 'returned_at' => now()->subDays(14)]);

        $this->delete(route('staf.buku.copies.destroy', $lent))->assertSessionHas('error');
        $this->delete(route('staf.buku.copies.destroy', $spare))->assertSessionHas('success');
        $this->assertModelExists($lent);
        $this->assertModelMissing($spare);

        // The edit form sends no count: the title's copies stay as they are.
        $this->put(route('staf.buku.update', $book), [
            'type' => 'fisik', 'title' => 'Hukum Agraria Indonesia (ubah)', 'authors' => ['Boedi Harsono'], 'publisher' => 'Djambatan', 'language' => 'Indonesia',
            'ddc_class' => '300', 'collection_type' => 'Buku teks', 'acquisition' => 'Pembelian', 'call_number' => '346.04 HAR h', 'rack_id' => null,
        ])->assertSessionHasNoErrors();
        $this->assertSame(2, $book->copies()->count());
    }

    public function test_titles_are_added_to_one_print_list_in_the_order_chosen()
    {
        $hukum = $this->entry(['copies' => 2, 'inventory_start' => 23001]);
        $geodesi = $this->entry(['title' => 'Geodesi Satelit', 'isbn' => null, 'call_number' => '526.1 ABI g', 'copies' => 1, 'inventory_start' => 23005]);

        $this->getJson(route('staf.buku.labels.search', ['q' => 'geodesi']))->assertJsonCount(1)->assertJsonPath('0.id', $geodesi->id)->assertJsonPath('0.copies', 1);
        $this->getJson(route('staf.buku.labels.search', ['q' => '26P23002']))->assertJsonPath('0.id', $hukum->id);

        // Geodesi first, as it was added first; then both copies of Hukum.
        $this->get(route('staf.buku.labels', ['buku' => [$geodesi->id, $hukum->id]]))->assertInertia(fn (Assert $page) => $page
            ->where('chosen.0.title', 'Geodesi Satelit')->where('chosen.1.copies', 2)
            ->where('labels', fn ($labels) => collect($labels)->pluck('code')->all() === ['26P23005', '26P23001', '26P23002']));

        // An empty print list shows no labels, not the whole catalogue.
        $this->get(route('staf.buku.labels', ['buku' => [0]]))->assertInertia(fn (Assert $page) => $page->has('labels', 0)->has('chosen', 0));
    }

    public function test_the_same_title_is_found_by_title_or_isbn_while_entering()
    {
        $book = $this->entry();
        $this->entry(['title' => 'Geodesi Satelit', 'isbn' => null, 'call_number' => '526.1 ABI g']);

        $this->getJson(route('staf.buku.same', ['judul' => 'hukum agraria indonesia']))
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $book->id)->assertJsonPath('0.copies', 1)
            ->assertJsonPath('0.acquisitions.Pembelian', 1)->assertJsonPath('0.call_number', '346.04 HAR h');
        $this->getJson(route('staf.buku.same', ['judul' => 'x', 'isbn' => '9794280012']))->assertJsonPath('0.id', $book->id);
        $this->getJson(route('staf.buku.same', ['judul' => 'Huk']))->assertExactJson([]);
    }

    public function test_a_new_edition_starts_from_the_cover_of_the_old_one()
    {
        Storage::fake('local');
        $old = $this->entry(['cover' => UploadedFile::fake()->image('sampul.jpg')]);

        $new = $this->entry(['year' => 2020, 'edition' => 'Ed. revisi', 'copy_cover_from' => $old->id]);

        $this->assertNotSame($old->cover_path, $new->cover_path);
        Storage::disk('local')->assertExists([$old->cover_path, $new->cover_path]);
    }

    public function test_e_books_get_no_copies()
    {
        $ebook = $this->entry(['type' => 'ebook', 'title' => 'E-book Agraria', 'format' => 'PDF', 'license_count' => 1, 'status' => 'Terbit']);

        $this->post(route('staf.buku.copies', $ebook), ['count' => 1, 'acquisition' => 'Pembelian'])->assertNotFound();
    }

    public function test_the_dashboard_counts_new_copies_by_their_own_source_and_year()
    {
        // Read in several parts, as the real catalogue is.
        DashboardController::$growthChunk = 2;
        $this->beforeApplicationDestroyed(fn () => DashboardController::$growthChunk = 5000);
        $book = $this->entry(['copies' => 2]);
        $this->post(route('staf.buku.copies', $book), ['count' => 1, 'acquisition' => 'Sumbangan luar', 'acquired_year' => 2024]);
        $this->actingAs(User::factory()->admin()->create());

        $this->get('/staf')->assertInertia(fn (Assert $page) => $page
            ->where('growth.years.6', 2026)
            ->where('growth.types.Semua jenis.6', [2, 0, 0, 0, 0, 0, 0, 0])
            ->where('growth.types.Semua jenis.4', [0, 0, 0, 1, 0, 0, 0, 0]));
    }
}
