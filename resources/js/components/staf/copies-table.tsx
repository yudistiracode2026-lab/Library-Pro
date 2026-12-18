import { AddCopiesDialog, type TitleSummary } from '@/components/staf/book-copies';
import { type SelectOption } from '@/types';
import { router } from '@inertiajs/react';
import { CopyPlus, LoaderCircle, QrCode, Save, Trash2 } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';

interface Copy {
    id: number;
    code: string;
    inventory: number | null;
    year: number | null;
    acquisition: string | null;
    donor: string | null;
    status: string;
    loans: number;
}

type Draft = { inventory: string; year: string; acquisition: string; donor: string };

const STATUS: Record<string, string> = { tersedia: 'Tersedia', dipinjam: 'Dipinjam', perbaikan: 'Perbaikan', hilang: 'Hilang' };
const cell =
    'h-9 w-full rounded-[8px] border-[1.5px] border-slate-300 bg-white px-2 text-[13px] font-normal text-fg-1 outline-none focus:border-teal-400 dark:bg-slate-800';

const draftOf = (c: Copy): Draft => ({
    inventory: c.inventory ? String(c.inventory) : '',
    year: c.year ? String(c.year) : '',
    acquisition: c.acquisition ?? 'Pembelian',
    donor: c.donor ?? '',
});

/**
 * The copies of a printed title in its edit form, one row each: inventory
 * number, year of acquisition, source and donor can be corrected per copy.
 * The code on the label follows them.
 */
export function CopiesTable({ book, acquisitions, nextInventory }: { book: TitleSummary; acquisitions: SelectOption[]; nextInventory: number }) {
    const [copies, setCopies] = useState<Copy[] | null>(null);
    const [drafts, setDrafts] = useState<Record<number, Draft>>({});
    const [errors, setErrors] = useState<Record<number, string>>({});
    const [busy, setBusy] = useState<number | null>(null);
    const [adding, setAdding] = useState(false);

    const load = useCallback(() => {
        fetch(route('staf.buku.copies.index', book.id), { headers: { Accept: 'application/json' } })
            .then((r) => r.json())
            .then((list: Copy[]) => {
                setCopies(list);
                setDrafts(Object.fromEntries(list.map((c) => [c.id, draftOf(c)])));
                setErrors({});
            });
    }, [book.id]);

    useEffect(load, [load]);

    const change = (id: number, key: keyof Draft, value: string) => setDrafts((d) => ({ ...d, [id]: { ...d[id], [key]: value } }));
    const dirty = (c: Copy) => JSON.stringify(drafts[c.id]) !== JSON.stringify(draftOf(c));
    const options = { preserveScroll: true, preserveState: true, only: ['records', 'flash'], onFinish: () => setBusy(null) };

    const save = (c: Copy) => {
        const d = drafts[c.id];
        setBusy(c.id);
        router.patch(
            route('staf.buku.copies.update', c.id),
            { inventory: d.inventory || null, year: d.year || null, acquisition: d.acquisition, donor: d.donor || null },
            {
                ...options,
                onSuccess: load,
                onError: (e) => setErrors((all) => ({ ...all, [c.id]: Object.values(e)[0] })),
            },
        );
    };

    const remove = (c: Copy) => {
        if (!window.confirm(`Hapus eksemplar ${c.code}? Labelnya tidak berlaku lagi.`)) return;
        setBusy(c.id);
        router.delete(route('staf.buku.copies.destroy', c.id), { ...options, onSuccess: load });
    };

    return (
        <div className="flex flex-col gap-2 sm:col-span-2">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <span className="text-[13px] font-semibold">
                    Eksemplar {copies && <span className="text-fg-3 font-normal">({copies.length})</span>}
                </span>
                <button
                    type="button"
                    onClick={() => setAdding(true)}
                    className="flex h-9 cursor-pointer items-center gap-1.5 rounded-md bg-teal-600 px-3 text-[13px] font-semibold text-white hover:bg-teal-700"
                >
                    <CopyPlus className="size-4" />
                    Tambah eksemplar
                </button>
            </div>
            <span className="text-fg-3 text-xs">
                Setiap eksemplar punya no. inventaris, tahun pengadaan, dan asal sendiri. Kode label mengikuti ketiganya, jadi cetak ulang labelnya
                kalau kodenya berubah.
            </span>

            {/* Enter in a cell must not submit the book form around this table. */}
            <div
                className="overflow-x-auto rounded-md border border-slate-200 dark:border-slate-700"
                onKeyDown={(e) => e.key === 'Enter' && e.target instanceof HTMLInputElement && e.preventDefault()}
            >
                <table className="w-full min-w-[720px] text-left text-[13px]">
                    <thead className="text-fg-3 bg-slate-50 text-xs dark:bg-slate-900">
                        <tr>
                            <th className="px-2.5 py-2 font-semibold">Kode label</th>
                            <th className="w-[110px] px-1.5 py-2 font-semibold">No. inventaris</th>
                            <th className="w-[84px] px-1.5 py-2 font-semibold">Tahun</th>
                            <th className="w-[190px] px-1.5 py-2 font-semibold">Asal perolehan</th>
                            <th className="px-1.5 py-2 font-semibold">Penyumbang</th>
                            <th className="w-[112px] px-2 py-2" />
                        </tr>
                    </thead>
                    <tbody>
                        {copies === null && (
                            <tr>
                                <td colSpan={6} className="text-fg-3 px-3 py-4 text-center">
                                    <LoaderCircle className="mx-auto size-5 animate-spin" />
                                </td>
                            </tr>
                        )}
                        {copies?.length === 0 && (
                            <tr>
                                <td colSpan={6} className="text-fg-3 px-3 py-4 text-center">
                                    Belum ada eksemplar.
                                </td>
                            </tr>
                        )}
                        {copies?.map((c) => {
                            const d = drafts[c.id] ?? draftOf(c);
                            const donation = d.acquisition.startsWith('Sumbangan');

                            return (
                                <tr key={c.id} className="border-t border-slate-200 align-top dark:border-slate-700">
                                    <td className="px-2.5 py-2">
                                        <span className="font-mono font-semibold">{c.code}</span>
                                        <span className="text-fg-3 block text-[11px]">
                                            {STATUS[c.status] ?? c.status}
                                            {c.loans > 0 && ` · ${c.loans}x dipinjam`}
                                        </span>
                                        {errors[c.id] && <span className="text-danger block text-xs">{errors[c.id]}</span>}
                                    </td>
                                    <td className="px-1.5 py-1.5">
                                        <input
                                            type="number"
                                            aria-label={`No. inventaris ${c.code}`}
                                            value={d.inventory}
                                            onChange={(e) => change(c.id, 'inventory', e.target.value)}
                                            className={cell}
                                        />
                                    </td>
                                    <td className="px-1.5 py-1.5">
                                        <input
                                            type="number"
                                            aria-label={`Tahun pengadaan ${c.code}`}
                                            value={d.year}
                                            onChange={(e) => change(c.id, 'year', e.target.value)}
                                            className={cell}
                                        />
                                    </td>
                                    <td className="px-1.5 py-1.5">
                                        <select
                                            aria-label={`Asal perolehan ${c.code}`}
                                            value={d.acquisition}
                                            onChange={(e) => change(c.id, 'acquisition', e.target.value)}
                                            className={cell}
                                        >
                                            {acquisitions.map((a) => (
                                                <option key={a.value} value={a.value}>
                                                    {a.label}
                                                </option>
                                            ))}
                                        </select>
                                    </td>
                                    <td className="px-1.5 py-1.5">
                                        {donation ? (
                                            <input
                                                aria-label={`Penyumbang ${c.code}`}
                                                value={d.donor}
                                                onChange={(e) => change(c.id, 'donor', e.target.value)}
                                                placeholder="Nama orang atau instansi"
                                                className={cell}
                                            />
                                        ) : (
                                            <span className="text-fg-3 block pt-2">-</span>
                                        )}
                                    </td>
                                    <td className="px-2 py-1.5">
                                        <div className="flex justify-end gap-1">
                                            {dirty(c) ? (
                                                <button
                                                    type="button"
                                                    onClick={() => save(c)}
                                                    disabled={busy === c.id}
                                                    title="Simpan eksemplar ini"
                                                    className="flex h-9 cursor-pointer items-center gap-1 rounded-[8px] bg-teal-600 px-2.5 text-xs font-semibold text-white hover:bg-teal-700 disabled:opacity-60"
                                                >
                                                    {busy === c.id ? <LoaderCircle className="size-4 animate-spin" /> : <Save className="size-4" />}
                                                    Simpan
                                                </button>
                                            ) : (
                                                <a
                                                    href={route('staf.buku.labels', { kode: [c.code] })}
                                                    target="_blank"
                                                    rel="noopener"
                                                    title={`Cetak label ${c.code}`}
                                                    aria-label={`Cetak label ${c.code}`}
                                                    className="text-fg-2 grid size-9 place-items-center rounded-[8px] hover:bg-teal-50 hover:text-teal-700"
                                                >
                                                    <QrCode className="size-4" />
                                                </a>
                                            )}
                                            <button
                                                type="button"
                                                onClick={() => remove(c)}
                                                disabled={busy === c.id || c.loans > 0 || c.status !== 'tersedia'}
                                                title={c.loans > 0 ? 'Punya riwayat peminjaman, tidak bisa dihapus' : `Hapus eksemplar ${c.code}`}
                                                aria-label={`Hapus eksemplar ${c.code}`}
                                                className="text-fg-2 hover:bg-danger-soft hover:text-danger grid size-9 cursor-pointer place-items-center rounded-[8px] disabled:cursor-not-allowed disabled:opacity-30"
                                            >
                                                <Trash2 className="size-4" />
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>

            <AddCopiesDialog
                book={adding ? { ...book, copies: copies?.length ?? book.copies } : null}
                acquisitions={acquisitions}
                nextInventory={nextInventory}
                onClose={() => setAdding(false)}
                onDone={() => {
                    setAdding(false);
                    load();
                }}
            />
        </div>
    );
}
