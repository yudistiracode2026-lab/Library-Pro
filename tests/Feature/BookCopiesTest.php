<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Http\Controllers\Staf\DashboardController;
use App\Models\Book;
use App\Models\BookCopy;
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
