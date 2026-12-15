import { BookCover } from '@/components/book-cover';
import { type FormValues } from '@/components/staf/master/record-form';
import { inputClass } from '@/components/staf/ui';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { type SelectOption, type SharedData } from '@/types';
import { router, useForm } from '@inertiajs/react';
import { BookOpen, CopyPlus, Files, LoaderCircle, QrCode } from 'lucide-react';
import { type FormEvent, useEffect, useState } from 'react';

/** What the copy dialog and the same-title check need of a title. */
export interface TitleSummary {
    id: number;
    type: 'fisik' | 'ebook';
    title: string;
    authors: string[];
    publisher: string;
    year: number | null;
    edition: string | null;
    isbn: string | null;
    ddc_class: string;
    cover: string | null;
    acquisition: string | null;
    donor: string | null;
    copies: number;
}

/** A title found by the same-title check: the summary plus what a new edition can start from. */
export interface SameTitleBook extends TitleSummary {
    series_title: string | null;
    subjects: string[];
    publish_place: string | null;
    collation: string | null;
    language: string;
    classification: string | null;
    abstract: string | null;
    collection_type: string;
    material_type: string | null;
    call_number: string | null;
    rack_id: string;
    acquisitions: Record<string, number>;
}

const isDonation = (acquisition: string) => acquisition.startsWith('Sumbangan');
const label = 'flex flex-col gap-1.5 text-[13px] font-semibold';
const hint = 'text-fg-3 text-xs font-normal';

/**
 * More copies of a title already catalogued. Only the copies are entered:
 * how many, where they came from, and their inventory numbers. Their labels
 * can be printed straight after.
 */
export function AddCopiesDialog({
    book,
    acquisitions,
    nextInventory,
    onClose,
    onDone,
}: {
    book: TitleSummary | null;
    acquisitions: SelectOption[];
    nextInventory: number;
    onClose: () => void;
    /** After "Selesai"; by default the dialog just closes. */
    onDone?: () => void;
}) {
    const form = useForm({ count: '1', acquisition: 'Pembelian', donor: '', acquired_year: '', inventory_start: '' });
    const [added, setAdded] = useState<string[] | null>(null);

    useEffect(() => {
        if (!book) return;
        setAdded(null);
        form.clearErrors();
        form.setData({ count: '1', acquisition: book.acquisition ?? 'Pembelian', donor: book.donor ?? '', acquired_year: '', inventory_start: '' });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [book?.id]);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        // Opened from the entry form: its submit must not reach that form too (React events follow the component tree).
        e.stopPropagation();
        if (!book) return;
        form.post(route('staf.buku.copies', book.id), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: (page) => setAdded((page.props as unknown as SharedData).flash.newCopies?.codes ?? []),
        });
    };

    const finish = () => (onDone ? onDone() : onClose());
    const count = Number(form.data.count) || 0;
    const first = Number(form.data.inventory_start) || nextInventory;
    const year = String(Number(form.data.acquired_year) || new Date().getFullYear()).slice(-2);
    const code = acquisitions.find((a) => a.value === form.data.acquisition)?.label.match(/\(([A-Z]+)\)$/)?.[1] ?? 'P';
    const preview = count > 1 ? `${year}${code}${first} s.d. ${year}${code}${first + count - 1}` : `${year}${code}${first}`;

    return (
        <Dialog open={book !== null} onOpenChange={(open) => !open && !form.processing && (added ? finish() : onClose())}>
            <DialogContent className="max-h-[100dvh] max-w-lg gap-4 overflow-y-auto p-5 sm:p-6">
                <DialogTitle className="text-fg-1 flex items-center gap-2 text-lg">
                    <CopyPlus className="size-5 text-teal-600" />
                    Tambah eksemplar
                </DialogTitle>
                {book && (
                    <div className="flex items-center gap-3 rounded-lg bg-slate-50 p-3 dark:bg-slate-900">
                        <BookCover cover={book.cover} ddc={book.ddc_class} className="grid h-[58px] w-10 place-items-center rounded-xs text-white">
                            <BookOpen className="size-4" />
                        </BookCover>
                        <DialogDescription asChild>
                            <div className="flex min-w-0 flex-col text-sm">
                                <span className="text-fg-1 line-clamp-2 font-semibold">{book.title}</span>
                                <span className="text-fg-3 truncate text-xs">
                                    {[book.authors.join('; '), book.publisher, book.year, book.edition].filter(Boolean).join(' · ')}
                                </span>
                                <span className="text-fg-2 text-xs">Sekarang {book.copies} eksemplar</span>
                            </div>
                        </DialogDescription>
                    </div>
                )}

                {added ? (
                    <div className="flex flex-col gap-4">
                        <p className="text-fg-2 text-sm">
                            <b className="text-fg-1">{added.length} eksemplar</b> ditambahkan:{' '}
                            <span className="font-mono text-[13px]">{added.join(', ')}</span>
                        </p>
                        <div className="flex flex-wrap justify-end gap-2">
                            <a
                                href={route('staf.buku.labels', { kode: added })}
                                target="_blank"
                                rel="noopener"
                                className="text-fg-1 flex h-11 items-center gap-2 rounded-md border border-slate-200 bg-white px-4 font-semibold hover:bg-slate-100 dark:bg-slate-800"
                            >
                                <QrCode className="size-4" />
                                Cetak label
                            </a>
                            <button
                                type="button"
                                onClick={finish}
                                className="h-11 cursor-pointer rounded-md bg-teal-600 px-5 font-semibold text-white hover:bg-teal-700"
                            >
                                Selesai
                            </button>
                        </div>
                    </div>
                ) : (
                    <form onSubmit={submit} className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <label className={label}>
                            Jumlah eksemplar baru
                            <input
                                type="number"
                                min={1}
                                max={200}
                                required
                                autoFocus
                                value={form.data.count}
                                onChange={(e) => form.setData('count', e.target.value)}
                                className={inputClass}
                            />
                            {form.errors.count && <span className="text-danger text-xs font-normal">{form.errors.count}</span>}
                        </label>
                        <label className={label}>
                            Asal perolehan
                            <select
                                value={form.data.acquisition}
                                onChange={(e) => form.setData('acquisition', e.target.value)}
                                className={inputClass}
                            >
                                {acquisitions.map((a) => (
                                    <option key={a.value} value={a.value}>
                                        {a.label}
                                    </option>
                                ))}
                            </select>
                        </label>
                        {isDonation(form.data.acquisition) && (
                            <label className={`${label} sm:col-span-2`}>
                                Nama penyumbang
                                <input
                                    value={form.data.donor}
                                    onChange={(e) => form.setData('donor', e.target.value)}
                                    placeholder="Nama orang atau instansi"
                                    className={inputClass}
                                />
                            </label>
                        )}
                        <label className={label}>
                            No. inventaris awal
                            <input
                                type="number"
                                min={1}
                                value={form.data.inventory_start}
                                onChange={(e) => form.setData('inventory_start', e.target.value)}
                                placeholder={String(nextInventory)}
                                className={inputClass}
                            />
                            {form.errors.inventory_start ? (
                                <span className="text-danger text-xs font-normal">{form.errors.inventory_start}</span>
                            ) : (
                                <span className={hint}>Kosongkan: lanjut dari nomor terakhir</span>
                            )}
                        </label>
                        <label className={label}>
                            Tahun pengadaan
                            <input
                                type="number"
                                value={form.data.acquired_year}
                                onChange={(e) => form.setData('acquired_year', e.target.value)}
                                placeholder={String(new Date().getFullYear())}
                                className={inputClass}
                            />
                        </label>
                        <p className="text-fg-2 rounded-md bg-teal-50 px-3 py-2 text-[13px] sm:col-span-2 dark:bg-teal-950">
                            Kode label: <span className="font-mono font-semibold">{count > 0 ? preview : '-'}</span>
                        </p>
                        <div className="flex justify-end gap-2 sm:col-span-2">
                            <button
                                type="button"
                                onClick={onClose}
                                className="h-11 cursor-pointer rounded-md border border-slate-200 bg-white px-[18px] font-semibold hover:bg-slate-100 dark:bg-slate-800"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                disabled={form.processing}
                                className="flex h-11 cursor-pointer items-center gap-2 rounded-md bg-teal-600 px-5 font-semibold text-white hover:bg-teal-700 disabled:opacity-70"
                            >
                                {form.processing && <LoaderCircle className="size-4 animate-spin" />}
                                Tambahkan
                            </button>
                        </div>
                    </form>
                )}
            </DialogContent>
        </Dialog>
    );
}

/**
 * Under the title of a new entry: titles already in the catalogue with the
 * same title or ISBN. The same edition only needs more copies; another
 * edition can start from that title's data and cover.
 */
export function SameTitle({
    values,
    set,
    acquisitions,
    nextInventory,
}: {
    values: FormValues;
    set: (name: string, value: FormValues[string]) => void;
    acquisitions: SelectOption[];
    nextInventory: number;
}) {
    const title = String(values.title ?? '').trim();
    const isbn = String(values.isbn ?? '').trim();
    const [found, setFound] = useState<SameTitleBook[]>([]);
    const [adding, setAdding] = useState<SameTitleBook | null>(null);
    const [copied, setCopied] = useState<SameTitleBook | null>(null);
    const editing = Boolean(values._id);

    useEffect(() => {
        if (editing || (title.length < 5 && isbn.replace(/[^0-9xX]/g, '').length < 10)) {
            setFound([]);
            return;
        }
        const controller = new AbortController();
        const timer = setTimeout(() => {
            fetch(route('staf.buku.same', { judul: title, isbn }), { headers: { Accept: 'application/json' }, signal: controller.signal })
                .then((r) => (r.ok ? r.json() : []))
                .then(setFound)
                .catch(() => {});
        }, 450);

        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [title, isbn, editing]);

    const copyFrom = (b: SameTitleBook) => {
        set('type', b.type);
        set('series_title', b.series_title ?? '');
        set('authors', b.authors);
        set('publisher', b.publisher);
        set('publish_place', b.publish_place ?? '');
        set('collation', b.collation ?? '');
        set('language', b.language);
        set('classification', b.classification ?? '');
        set('ddc_class', b.ddc_class);
        set('collection_type', b.collection_type);
        set('material_type', b.material_type ?? '');
        set('subjects', b.subjects);
        set('abstract', b.abstract ?? '');
        set('call_number', b.call_number ?? '');
        set('rack_id', b.rack_id);
        set('cover_url', b.cover);
        set('copy_cover_from', b.cover ? b.id : null);
        // Another edition: its own year, edition and ISBN.
        set('year', '');
        set('edition', '');
        set('isbn', '');
        setCopied(b);
    };

    if (editing) return null;

    if (copied) {
        return (
            <p className="text-fg-2 rounded-md bg-teal-50 px-3 py-2 text-[13px] dark:bg-teal-950">
                Data dan sampul disalin dari <b>{copied.title}</b>
                {copied.year ? ` (${copied.year})` : ''}. Isi tahun terbit, edisi, dan ISBN edisi ini, lalu periksa data lainnya.
            </p>
        );
    }

    if (found.length === 0) return null;

    return (
        <div className="border-warning bg-warning-soft flex flex-col gap-2 rounded-md border p-3 text-[13px]">
            <span className="font-semibold text-amber-900">
                Judul ini sudah ada di katalog. Kalau edisinya sama, cukup tambah eksemplar, tidak perlu entri ulang.
            </span>
            {found.map((b) => (
                <div key={b.id} className="flex flex-wrap items-center gap-3 rounded-md bg-white p-2.5 dark:bg-slate-800">
                    <BookCover cover={b.cover} ddc={b.ddc_class} className="grid h-[52px] w-9 flex-none place-items-center rounded-xs text-white">
                        <BookOpen className="size-3.5" />
                    </BookCover>
                    <div className="flex min-w-0 flex-1 flex-col">
                        <span className="text-fg-1 line-clamp-2 font-semibold">{b.title}</span>
                        <span className="text-fg-3 truncate text-xs">
                            {[b.authors.join('; '), b.publisher, b.year ?? 'tanpa tahun', b.edition, b.isbn && `ISBN ${b.isbn}`]
                                .filter(Boolean)
                                .join(' · ')}
                        </span>
                        <span className="text-fg-2 text-xs">
                            {b.type === 'ebook'
                                ? 'E-book'
                                : `${b.copies} eksemplar${
                                      Object.keys(b.acquisitions).length
                                          ? ` (${Object.entries(b.acquisitions)
                                                .map(([a, n]) => `${n} ${a.toLowerCase()}`)
                                                .join(', ')})`
                                          : ''
                                  }`}
                        </span>
                    </div>
                    <div className="flex flex-wrap gap-1.5">
                        {b.type === 'fisik' && (
                            <button
                                type="button"
                                onClick={() => setAdding(b)}
                                className="flex h-9 cursor-pointer items-center gap-1.5 rounded-md bg-teal-600 px-3 text-[13px] font-semibold text-white hover:bg-teal-700"
                            >
                                <CopyPlus className="size-4" />
                                Tambah eksemplar
                            </button>
                        )}
                        <button
                            type="button"
                            onClick={() => copyFrom(b)}
                            title="Untuk edisi atau tahun terbit lain: data dan sampul judul ini disalin ke formulir"
                            className="text-fg-1 flex h-9 cursor-pointer items-center gap-1.5 rounded-md border border-slate-200 bg-white px-3 text-[13px] font-semibold hover:bg-slate-100 dark:bg-slate-800"
                        >
                            <Files className="size-4" />
                            Salin untuk edisi lain
                        </button>
                    </div>
                </div>
            ))}
            <AddCopiesDialog
                book={adding}
                acquisitions={acquisitions}
                nextInventory={nextInventory}
                onClose={() => setAdding(null)}
                // The entry form is not needed any more: show that title in the list.
                onDone={() => router.visit(route('staf.buku', { q: adding?.title }))}
            />
        </div>
    );
}
