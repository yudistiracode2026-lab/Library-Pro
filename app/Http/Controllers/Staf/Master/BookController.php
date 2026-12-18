<?php

namespace App\Http\Controllers\Staf\Master;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Staf\Master\Concerns\SortsRecords;
use App\Models\Author;
use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Publisher;
use App\Models\Rack;
use App\Models\Subject;
use App\Services\DdcSuggestions;
use App\Support\CsvExport;
use App\Support\MasterOptions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BookController extends Controller
{
    use SortsRecords;

    /** Ten A4 sheets of 21 medium labels a page. */
    private const LABELS_PER_PAGE = 210;

    public function index(Request $request): Response
    {
        $books = $this->sorted($this->query($request), $request, $this->sortColumns(), fn ($b) => $b->latest('id'))->paginate(25)->withQueryString();
        $sources = $this->copySources($books->pluck('id')->all());

        return Inertia::render('staf/master/buku', [
            'records' => $books->through(fn (Book $b) => [...$this->row($b), 'sources' => $sources[$b->id] ?? []]),
            'filters' => ['q' => $request->string('q')->toString(), 'jenis' => $request->string('jenis')->toString(), ...$this->sortFilters($request, $this->sortColumns())],
            'summary' => [
                'printed' => Book::where('type', Book::PRINTED)->count(),
                'copies' => BookCopy::count(),
                'ebooks' => Book::where('type', Book::EBOOK)->count(),
            ],
            'options' => [
                'types' => MasterOptions::forSelect(MasterOptions::BOOK_TYPES),
                'ddc' => collect(MasterOptions::DDC_CLASSES)->map(fn ($l, $c) => ['value' => (string) $c, 'label' => "{$c} · {$l}"])->values(),
                'collectionTypes' => MasterOptions::collectionTypeOptions(),
                'materialTypes' => MasterOptions::forSelect(MasterOptions::MATERIAL_TYPES),
                'acquisitions' => MasterOptions::acquisitionOptions(),
                'formats' => MasterOptions::forSelect(MasterOptions::EBOOK_FORMATS),
                'ebookStatuses' => MasterOptions::forSelect(MasterOptions::EBOOK_STATUSES),
                'racks' => Rack::orderBy('code')->get()->map(fn (Rack $r) => ['value' => (string) $r->id, 'label' => "{$r->code} · {$r->name}"]),
                'languages' => MasterOptions::forSelect(MasterOptions::LANGUAGES),
                'nextInventory' => Book::nextInventoryNumber(),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        DB::transaction(function () use ($request, $data) {
            $book = Book::create($this->attributes($data));
            $this->saveRelations($request, $book, $data);

            if ($book->isPrinted()) {
                $book->syncCopyCount((int) $data['copies'], $data['inventory_start'] ?? null, $data['acquired_year'] ?? null);
            }
            if (! $request->hasFile('cover') && ($source = Book::find($data['copy_cover_from'] ?? 0))) {
                $book->copyCoverFrom($source);
            }
        });

        return back()->with('success', 'Koleksi ditambahkan.');
    }

    public function update(Request $request, Book $record): RedirectResponse
    {
        $data = $this->validated($request);

        DB::transaction(function () use ($request, $record, $data) {
            $record->update($this->attributes($data));
            $this->saveRelations($request, $record, $data);

            if ($record->isPrinted()) {
                // The edit form manages copies one by one (copies table) and sends no count.
                isset($data['copies']) && $record->syncCopyCount((int) $data['copies'], $data['inventory_start'] ?? null, $data['acquired_year'] ?? null);
            } else {
                $record->syncCopyCount(0);
            }
        });

        return back()->with('success', 'Perubahan disimpan.');
    }

    /**
     * Attaches the PDF of an e-book. EPUB titles are listed but only PDF can
     * be read in the member portal for now.
     */
    public function uploadFile(Request $request, Book $book): RedirectResponse
    {
        abort_unless($book->type === Book::EBOOK, 404);
        $file = $request->validate(['file' => ['required', 'file', 'mimes:pdf', 'max:51200']], [], ['file' => 'berkas e-book'])['file'];

        if ($book->file_path) {
            Storage::disk('local')->delete($book->file_path);
        }

        $book->update([
            'file_path' => $file->storeAs('ebook', "ebook-{$book->id}-".now()->format('YmdHis').'.pdf', 'local'),
            'format' => 'PDF',
            'file_size_mb' => round($file->getSize() / 1048576, 1),
        ]);

        return back()->with('success', "Berkas {$book->title} terunggah.");
    }

    /**
     * Up to 12 names starting with (then containing) what was typed, for the
     * author, publisher, subject and place fields: the master lists are too
     * long to send with the page.
     */
    public function suggest(Request $request): JsonResponse
    {
        $q = trim($request->string('q')->toString());
        $kind = $request->string('jenis')->toString();

        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        [$query, $column] = match ($kind) {
            'penerbit' => [Publisher::query(), 'name'],
            'subjek' => [Subject::query(), 'name'],
            'tempat' => [Book::query()->whereNotNull('publish_place')->distinct(), 'publish_place'],
            default => [Author::query(), 'name'],
        };

        $starts = (clone $query)->where($column, 'like', "{$q}%")->orderBy($column)->limit(12)->pluck($column);
        $contains = $starts->count() < 12
            ? (clone $query)->where($column, 'like', "%{$q}%")->where($column, 'not like', "{$q}%")->orderBy($column)->limit(12 - $starts->count())->pluck($column)
            : collect();

        return response()->json($starts->concat($contains)->values());
    }

    /**
     * Printable QR labels, one per copy: the QR holds the copy code that
     * circulation scans. For chosen titles, or for the list as filtered.
     */
    public function labels(Request $request): Response
    {
        $data = $request->validate([
            'buku' => ['nullable', 'array', 'max:200'],
            'buku.*' => ['integer'],
            'sejak' => ['nullable', 'date'],
            'ukuran' => ['nullable', 'in:sedang,kecil'],
            // Just the copies added a moment ago.
            'kode' => ['nullable', 'array', 'max:500'],
            'kode.*' => ['string', 'max:20'],
        ]);
        $ids = $data['buku'] ?? [];
        $books = $ids ? Book::whereIn('id', $ids) : $this->query($request)->setEagerLoads([]);

        $copies = BookCopy::query()
            ->join('books', 'books.id', '=', 'book_copies.book_id')
            ->whereIn('book_copies.book_id', $books->where('type', Book::PRINTED)->select('books.id'))
            ->when($data['sejak'] ?? null, fn ($c, $since) => $c->whereDate('book_copies.created_at', '>=', $since))
            ->when($data['kode'] ?? null, fn ($c, $codes) => $c->whereIn('book_copies.code', $codes))
            // Chosen titles print in the order they were added; a filtered list by title.
            ->when($ids, fn ($c) => $c->orderByRaw('CASE book_copies.book_id '.collect($ids)->map(fn ($id, $i) => 'WHEN '.(int) $id.' THEN '.$i)->implode(' ').' END'))
            ->orderBy('books.title')->orderBy('book_copies.id')
            ->with('book:id,title,call_number,author_id', 'book.author:id,name')
            ->select('book_copies.*')
            ->paginate(self::LABELS_PER_PAGE, pageName: 'hal')->withQueryString();

        return Inertia::render('staf/master/label', [
            'labels' => $copies->getCollection()->map(fn (BookCopy $c) => [
                'code' => $c->code,
                'call_number' => $c->book->call_number,
                'title' => $c->book->title,
                'author' => $c->book->author?->name,
            ]),
            'page' => ['current' => $copies->currentPage(), 'last' => $copies->lastPage(), 'total' => $copies->total()],
            // The print list: titles chosen one by one, in that order.
            'chosen' => Book::whereIn('id', $ids)->with('author:id,name')->withCount('copies')->get()
                ->sortBy(fn (Book $b) => array_search($b->id, $ids))->values()
                ->map(fn (Book $b) => ['id' => $b->id, 'title' => $b->title, 'author' => $b->author?->name, 'call_number' => $b->call_number, 'copies' => $b->type === Book::PRINTED ? $b->copies_count : 0]),
            'filters' => [
                'buku' => array_map('intval', $ids),
                'q' => $request->string('q')->toString(),
                'jenis' => $request->string('jenis')->toString(),
                'sejak' => $data['sejak'] ?? '',
                'ukuran' => $data['ukuran'] ?? 'sedang',
            ],
        ]);
    }

    /**
     * Printed titles to add to the label print list: by title, ISBN, call
     * number, or the code of one of their copies.
     */
    public function labelSearch(Request $request): JsonResponse
    {
        $q = trim($request->string('q')->toString());
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }
        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $q).'%';

        return response()->json(Book::query()
            ->where('type', Book::PRINTED)
            ->where(fn ($w) => $w->where('title', 'like', $like)->orWhere('isbn', 'like', $like)->orWhere('call_number', 'like', $like)
                ->orWhereHas('copies', fn ($c) => $c->where('code', $q)))
            ->with('author:id,name')->withCount('copies')
            ->orderByRaw('CASE WHEN title LIKE ? THEN 0 ELSE 1 END', [str_replace(['%', '_'], ['\\%', '\\_'], $q).'%'])
            ->orderBy('title')
            ->limit(10)->get()
            ->map(fn (Book $b) => ['id' => $b->id, 'title' => $b->title, 'author' => $b->author?->name, 'call_number' => $b->call_number, 'year' => $b->year, 'copies' => $b->copies_count]));
    }

    /**
     * Titles already in the catalogue that look like the one being entered:
     * the same ISBN, or a title containing what was typed. Exact matches
     * first. Each carries what a new edition can start from.
     */
    public function sameTitle(Request $request): JsonResponse
    {
        $data = $request->validate(['judul' => ['nullable', 'string', 'max:500'], 'isbn' => ['nullable', 'string', 'max:40']]);
        $title = trim(preg_replace('/\s+/', ' ', $data['judul'] ?? ''));
        $isbn = preg_replace('/[^0-9xX]/', '', $data['isbn'] ?? '');
        $key = fn (?string $t) => trim(preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower((string) $t)));

        if (mb_strlen($title) < 5 && strlen($isbn) < 10) {
            return response()->json([]);
        }

        $books = Book::query()
            ->with(['author', 'authors', 'subjects', 'publisher'])
            ->withCount('copies')
            ->where(fn ($q) => $q
                ->when(mb_strlen($title) >= 5, fn ($q) => $q->where('title', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $title).'%'))
                ->when(strlen($isbn) >= 10, fn ($q) => $q->orWhereRaw("REPLACE(REPLACE(isbn, '-', ''), ' ', '') = ?", [$isbn])))
            ->limit(30)
            ->get()
            ->sortBy(fn (Book $b) => [$key($b->title) === $key($title) || ($isbn !== '' && preg_replace('/[^0-9xX]/', '', (string) $b->isbn) === $isbn) ? 0 : 1, -$b->copies_count])
            ->take(5)
            ->values();

        return response()->json($books->map(fn (Book $b) => [
            ...$this->row($b),
            'acquisitions' => $b->copies()->selectRaw('acquisition, COUNT(*) AS n')->groupBy('acquisition')->pluck('n', 'acquisition'),
        ]));
    }

    /**
     * More copies of a title already catalogued: only the copies are new,
     * each with its own acquisition and inventory number.
     */
    public function addCopies(Request $request, Book $book): RedirectResponse
    {
        abort_unless($book->isPrinted(), 404);

        $data = $request->validate([
            'count' => ['required', 'integer', 'min:1', 'max:200'],
            'acquisition' => ['required', Rule::in(MasterOptions::ACQUISITIONS)],
            'donor' => ['nullable', 'string', 'max:255'],
            'inventory_start' => ['nullable', 'integer', 'min:1', 'max:99999999'],
            'acquired_year' => ['nullable', 'integer', 'min:2000', 'max:'.(now()->year + 1)],
        ], [], [
            'count' => 'jumlah eksemplar', 'acquisition' => 'asal perolehan', 'donor' => 'nama penyumbang',
            'inventory_start' => 'no. inventaris awal', 'acquired_year' => 'tahun pengadaan',
        ]);

        $before = $book->copies()->pluck('id');
        DB::transaction(fn () => $book->syncCopyCount(
            $before->count() + (int) $data['count'], $data['inventory_start'] ?? null, $data['acquired_year'] ?? null,
            $data['acquisition'], $data['donor'] ?? null,
        ));
        $codes = $book->copies()->whereNotIn('id', $before)->orderBy('id')->pluck('code')->all();

        return back()
            ->with('success', count($codes).' eksemplar ditambahkan ke '.$book->title.': '.implode(', ', $codes).'.')
            ->with('newCopies', ['book' => $book->id, 'codes' => $codes]);
    }

    /** The copies of a title, for the copies table in the edit form. */
    public function copies(Book $book): JsonResponse
    {
        return response()->json($book->copies()->withCount('loans')->orderBy('id')->get()->map(fn (BookCopy $c) => [
            'id' => $c->id,
            'code' => $c->code,
            'inventory' => $c->inventoryNumber(),
            'year' => $c->acquiredYear(),
            'acquisition' => $c->acquisition,
            'donor' => $c->donor,
            'status' => $c->status,
            'loans' => $c->loans_count,
        ]));
    }

    /**
     * Corrects one copy: its inventory number, year of acquisition, source
     * and donor. The code on its label follows the first three, so it only
     * changes when one of them does (an old code such as "00PP1278" stays
     * when only the donor is corrected).
     */
    public function updateCopy(Request $request, BookCopy $copy): RedirectResponse
    {
        $data = $request->validate([
            'inventory' => ['nullable', 'integer', 'min:1', 'max:99999999'],
            'year' => ['nullable', 'integer', 'min:1970', 'max:'.(now()->year + 1)],
            'acquisition' => ['required', Rule::in(MasterOptions::ACQUISITIONS)],
            'donor' => ['nullable', 'string', 'max:255'],
        ], [], ['inventory' => 'no. inventaris', 'year' => 'tahun pengadaan', 'acquisition' => 'asal perolehan', 'donor' => 'nama penyumbang']);

        $inventory = $data['inventory'] ?? null;
        $year = $data['year'] ?? null;
        $code = $copy->code;
        $changed = $inventory !== $copy->inventoryNumber() || $year !== $copy->acquiredYear() || $data['acquisition'] !== $copy->acquisition;

        if ($changed && $inventory && $year) {
            $code = sprintf('%02d', $year % 100).Book::acquisitionCode($data['acquisition']).$inventory;
            $taken = BookCopy::where('code', $code)->whereKeyNot($copy->id)->exists()
                || ($inventory !== $copy->inventoryNumber() && Book::inventoryNumbersInUse($copy->id)->contains($inventory));
            if ($taken) {
                throw ValidationException::withMessages(['inventory' => "No. inventaris {$inventory} sudah dipakai eksemplar lain."]);
            }
        }

        $old = $copy->code;
        $copy->update([
            'code' => strcasecmp($code, $old) === 0 ? $old : $code,
            'acquisition' => $data['acquisition'],
            'donor' => MasterOptions::isDonation($data['acquisition']) ? ($data['donor'] ?? null) : null,
        ]);

        return back()->with('success', $copy->code === $old
            ? "Eksemplar {$old} disimpan."
            : "Eksemplar disimpan. Kodenya berubah dari {$old} menjadi {$copy->code}: cetak ulang labelnya.");
    }

    /** Removes a copy that never left the library; one with loans stays for their history. */
    public function destroyCopy(BookCopy $copy): RedirectResponse
    {
        if ($copy->loans()->exists() || $copy->status !== BookCopy::AVAILABLE) {
            return back()->with('error', "Eksemplar {$copy->code} punya riwayat peminjaman atau sedang tidak di rak, jadi tidak bisa dihapus. Ubah statusnya lewat stock opname.");
        }

        $copy->delete();

        return back()->with('success', "Eksemplar {$copy->code} dihapus.");
    }

    /** DDC numbers to suggest for the title being catalogued (Library of Congress and this catalogue). */
    public function ddcSuggestions(Request $request, DdcSuggestions $suggestions): JsonResponse
    {
        $data = $request->validate([
            'isbn' => ['nullable', 'string', 'max:40'],
            'title' => ['nullable', 'string', 'max:500'],
            'subjects' => ['nullable', 'array', 'max:30'],
            'subjects.*' => ['string', 'max:255'],
            'id' => ['nullable', 'integer'],
        ]);

        return response()->json($suggestions->for($data['isbn'] ?? null, $data['title'] ?? null, $data['subjects'] ?? [], $data['id'] ?? null));
    }

    public function destroy(Book $record): RedirectResponse
    {
        if ($record->copies()->where('status', '!=', BookCopy::AVAILABLE)->exists()) {
            return back()->with('error', 'Koleksi ini masih punya eksemplar yang sedang dipinjam atau diproses.');
        }

        $record->delete();

        if ($record->cover_path) {
            Storage::disk('local')->delete($record->cover_path);
        }

        return back()->with('success', 'Koleksi dihapus.');
    }

    public function export(Request $request): StreamedResponse
    {
        $rows = $this->query($request)->with(['subjects', 'copies:id,book_id,acquisition,donor'])->orderBy('title')->lazy()->map(fn (Book $b) => [
            MasterOptions::BOOK_TYPES[$b->type], $b->title, $b->series_title, implode('; ', $b->authorNames()), $b->publisher->name, $b->publish_place,
            $b->year, $b->edition, $b->collation, $b->language, $b->isbn, $b->classification, $b->ddc_class, $b->material_type, $b->collectionCategory(), $b->collection_type,
            $b->subjects->pluck('name')->implode('; '),
            // Printed books: every source among the copies, "Pembelian (1); Sumbangan mahasiswa (4)".
            $b->isPrinted() && $b->copies->isNotEmpty()
                ? $b->copies->countBy('acquisition')->sortDesc()->map(fn ($n, $source) => "{$source} ({$n})")->implode('; ')
                : $b->acquisition,
            $b->isPrinted() && $b->copies->isNotEmpty() ? $b->copies->pluck('donor')->filter()->unique()->implode('; ') : $b->donor,
            $b->call_number, $b->rack?->code,
            $b->isPrinted() ? $b->copies_count : null, $b->isPrinted() ? $b->available_count : null,
            $b->format, $b->license_count, $b->status, $b->featured ? 'Ya' : '',
        ]);

        return CsvExport::download('buku-dan-ebook', [
            'Jenis', 'Judul', 'Judul seri', 'Pengarang', 'Penerbit', 'Tempat terbit', 'Tahun', 'Edisi', 'Kolasi', 'Bahasa', 'ISBN',
            'Klasifikasi', 'Kelas DDC', 'Jenis bahan', 'Jenis koleksi', 'Sub-jenis koleksi', 'Subjek', 'Asal perolehan', 'Donatur', 'No. panggil', 'Rak',
            'Eksemplar', 'Tersedia', 'Format', 'Lisensi', 'Status', 'Unggulan',
        ], $rows);
    }

    /**
     * Where the copies of each title came from, most first: one title can
     * hold bought and donated copies.
     *
     * @param  list<int>  $ids
     * @return array<int, list<array{acquisition: string|null, count: int, donors: list<string>}>>
     */
    private function copySources(array $ids): array
    {
        return BookCopy::query()->whereIn('book_id', $ids)->get(['book_id', 'acquisition', 'donor'])
            ->groupBy('book_id')
            ->map(fn ($copies) => $copies->groupBy('acquisition')
                ->map(fn ($group, $source) => [
                    'acquisition' => $source === '' ? null : $source,
                    'count' => $group->count(),
                    'donors' => $group->pluck('donor')->filter()->unique()->values()->all(),
                ])
                ->sortByDesc('count')->values()->all())
            ->all();
    }

    /**
     * Columns of the list that can be sorted by their header.
     *
     * @return array<string, mixed>
     */
    private function sortColumns(): array
    {
        return [
            'judul' => 'title',
            'jenis' => 'type',
            'perolehan' => 'acquisition',
            'koleksi' => 'collection_type',
            'bahan' => 'material_type',
            'lokasi' => 'call_number',
            'tersedia' => 'available_count',
            'status' => fn ($b, $direction) => $b->orderBy('status', $direction)->orderBy('available_count', $direction),
        ];
    }

    /**
     * @return Builder<Book>
     */
    private function query(Request $request): Builder
    {
        $q = trim($request->string('q')->toString());
        $type = $request->string('jenis')->toString();

        return Book::query()
            ->with(['author', 'authors', 'subjects', 'publisher', 'rack'])
            ->withCount(['copies', 'copies as available_count' => fn ($c) => $c->where('status', BookCopy::AVAILABLE)])
            ->when(in_array($type, [Book::PRINTED, Book::EBOOK], true), fn ($b) => $b->where('type', $type))
            ->when($q !== '', fn ($b) => $b->where(fn ($w) => $w
                ->where('title', 'like', "%{$q}%")
                ->orWhere('isbn', 'like', "%{$q}%")
                ->orWhere('call_number', 'like', "%{$q}%")
                ->orWhere('classification', 'like', "{$q}%")
                ->orWhereHas('authors', fn ($a) => $a->where('name', 'like', "%{$q}%"))
                ->orWhereHas('author', fn ($a) => $a->where('name', 'like', "%{$q}%"))
                ->orWhereHas('subjects', fn ($t) => $t->where('name', 'like', "%{$q}%"))
                ->orWhereHas('publisher', fn ($p) => $p->where('name', 'like', "%{$q}%"))));
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Book $b): array
    {
        return [
            'id' => $b->id,
            'type' => $b->type,
            'title' => $b->title,
            'series_title' => $b->series_title,
            'author' => $b->author->name,
            'authors' => $b->authorNames(),
            'subjects' => $b->subjects->pluck('name')->all(),
            'publisher' => $b->publisher->name,
            'publish_place' => $b->publish_place,
            'year' => $b->year,
            'edition' => $b->edition,
            'collation' => $b->collation,
            'language' => $b->language,
            'isbn' => $b->isbn,
            'classification' => $b->classification,
            'abstract' => $b->abstract,
            'cover' => $b->coverUrl(),
            'featured' => $b->featured,
            'ddc_class' => $b->ddc_class,
            'collection_type' => $b->collection_type,
            'collection_category' => $b->collectionCategory(),
            'material_type' => $b->material_type,
            'acquisition' => $b->acquisition,
            'donor' => $b->donor,
            'call_number' => $b->call_number,
            'rack_id' => $b->rack_id ? (string) $b->rack_id : '',
            'rack' => $b->rack?->code,
            'copies' => $b->copies_count,
            'available' => $b->available_count,
            'format' => $b->format,
            'file_size_mb' => $b->file_size_mb,
            'has_file' => $b->file_path !== null,
            'license_count' => $b->license_count,
            'status' => $b->status,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        $printed = $request->input('type') === Book::PRINTED;

        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(MasterOptions::BOOK_TYPES))],
            'title' => ['required', 'string', 'max:255'],
            'series_title' => ['nullable', 'string', 'max:255'],
            'authors' => ['required', 'array', 'min:1', 'max:20'],
            'authors.*' => ['required', 'string', 'max:255'],
            'publisher' => ['required', 'string', 'max:255'],
            'publish_place' => ['nullable', 'string', 'max:100'],
            'year' => ['nullable', 'integer', 'between:1800,'.(now()->year + 1)],
            'edition' => ['nullable', 'string', 'max:50'],
            'collation' => ['nullable', 'string', 'max:100'],
            'language' => ['required', Rule::in(MasterOptions::LANGUAGES)],
            'isbn' => ['nullable', 'string', 'max:20'],
            'classification' => ['nullable', 'string', 'max:40'],
            'ddc_class' => ['nullable', Rule::in(array_keys(MasterOptions::DDC_CLASSES))],
            'subjects' => ['nullable', 'array', 'max:20'],
            'subjects.*' => ['required', 'string', 'max:255'],
            'abstract' => ['nullable', 'string', 'max:10000'],
            'cover' => ['nullable', 'image', 'max:2048'],
            'featured' => ['boolean'],
            'collection_type' => ['required', Rule::in(MasterOptions::COLLECTION_TYPES)],
            'material_type' => ['nullable', Rule::in(MasterOptions::MATERIAL_TYPES)],
            'acquisition' => ['required', Rule::in(MasterOptions::ACQUISITIONS)],
            'donor' => ['nullable', 'string', 'max:255'],
            'call_number' => [$printed ? 'required' : 'nullable', 'string', 'max:40'],
            'rack_id' => ['nullable', 'exists:racks,id'],
            'copies' => [$printed && $request->isMethod('post') ? 'required' : 'nullable', 'integer', 'min:0', 'max:500'],
            'inventory_start' => ['nullable', 'integer', 'min:1', 'max:99999999'],
            'acquired_year' => ['nullable', 'integer', 'min:2000', 'max:'.(now()->year + 1)],
            // A new edition entered from an existing title ("Salin dari judul ini").
            'copy_cover_from' => ['nullable', 'integer'],
            'format' => [$printed ? 'nullable' : 'required', Rule::in(MasterOptions::EBOOK_FORMATS)],
            'file_size_mb' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'license_count' => [$printed ? 'nullable' : 'required', 'integer', 'min:1', 'max:9999'],
            'status' => [$printed ? 'nullable' : 'required', Rule::in(MasterOptions::EBOOK_STATUSES)],
        ], [
            'authors.required' => 'Isi minimal satu pengarang.',
        ], [
            'title' => 'judul', 'series_title' => 'judul seri', 'authors' => 'pengarang', 'publisher' => 'penerbit',
            'publish_place' => 'tempat terbit', 'year' => 'tahun', 'edition' => 'edisi', 'collation' => 'kolasi', 'language' => 'bahasa',
            'classification' => 'klasifikasi', 'subjects' => 'subjek', 'abstract' => 'abstrak', 'cover' => 'gambar sampul',
            'ddc_class' => 'kelas DDC', 'collection_type' => 'sub-jenis koleksi', 'material_type' => 'jenis bahan', 'acquisition' => 'asal perolehan',
            'call_number' => 'nomor panggil', 'rack_id' => 'rak', 'copies' => 'jumlah eksemplar', 'inventory_start' => 'no. inventaris awal', 'acquired_year' => 'tahun pengadaan',
            'license_count' => 'jumlah lisensi', 'file_size_mb' => 'ukuran berkas',
        ]);

        // The main class follows the classification number when there is one.
        $data['ddc_class'] = Book::ddcClassOf($data['classification'] ?? null) ?? ($data['ddc_class'] ?? null);

        if ($data['ddc_class'] === null) {
            throw ValidationException::withMessages(['ddc_class' => 'Isi klasifikasi atau pilih kelas DDC.']);
        }

        return $data;
    }

    /**
     * Authors, subjects and the cover image, which live outside the books row.
     *
     * @param  array<string, mixed>  $data
     */
    private function saveRelations(Request $request, Book $book, array $data): void
    {
        $book->syncAuthors($data['authors']);
        $book->syncSubjects($data['subjects'] ?? []);

        if ($request->hasFile('cover')) {
            $book->replaceCover($request->file('cover'));
        }
    }

    /**
     * Author and publisher are typed freely, as in the prototype; unknown
     * names become new master records.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        $printed = $data['type'] === Book::PRINTED;

        return [
            'type' => $data['type'],
            'title' => $data['title'],
            'series_title' => $data['series_title'] ?? null,
            'author_id' => Author::idForName($data['authors'][0]),
            'publisher_id' => Publisher::idForName($data['publisher']),
            'publish_place' => $data['publish_place'] ?? null,
            'year' => $data['year'] ?? null,
            'edition' => $data['edition'] ?? null,
            'collation' => $data['collation'] ?? null,
            'language' => $data['language'],
            'isbn' => $data['isbn'] ?? null,
            'classification' => $data['classification'] ?? null,
            'abstract' => $data['abstract'] ?? null,
            'featured' => (bool) ($data['featured'] ?? false),
            'ddc_class' => $data['ddc_class'],
            'collection_type' => $data['collection_type'],
            'material_type' => $data['material_type'] ?? Book::materialTypeOf($data['type'], $data['collection_type']),
            'acquisition' => $data['acquisition'],
            'donor' => MasterOptions::isDonation($data['acquisition']) ? ($data['donor'] ?? null) : null,
            'call_number' => $printed ? $data['call_number'] : null,
            'rack_id' => $printed ? $data['rack_id'] : null,
            'format' => $printed ? null : $data['format'],
            'file_size_mb' => $printed ? null : ($data['file_size_mb'] ?? null),
            'license_count' => $printed ? null : $data['license_count'],
            'status' => $printed ? null : $data['status'],
        ];
    }
}
