import { PresenceQr, type PresenceQrData } from '@/components/pemustaka/presence-qr';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { LoaderCircle, QrCode } from 'lucide-react';
import { useEffect, useState } from 'react';

type Payload = PresenceQrData & { purposes: string[] };

/** The signed-in staff member's own attendance QR, for the scanner at the desk. */
export function MyPresence() {
    const [open, setOpen] = useState(false);
    const [data, setData] = useState<Payload | null>(null);
    const [failed, setFailed] = useState(false);

    useEffect(() => {
        if (!open) return;
        let cancelled = false;
        setData(null);
        setFailed(false);
        fetch(route('pemustaka.presensi.code'), { headers: { Accept: 'application/json' } })
            .then((r) => (r.ok ? r.json() : Promise.reject(new Error(String(r.status)))))
            .then((payload: Payload) => !cancelled && setData(payload))
            .catch(() => !cancelled && setFailed(true));

        return () => {
            cancelled = true;
        };
    }, [open]);

    return (
        <>
            <button
                type="button"
                onClick={() => setOpen(true)}
                title="QR presensi saya"
                aria-label="QR presensi saya"
                className="flex h-9 flex-none cursor-pointer items-center gap-2 rounded-xl bg-teal-600 px-3 text-[13px] font-semibold text-white hover:bg-teal-700"
            >
                <QrCode className="size-4" />
                <span className="hidden sm:inline">QR presensi saya</span>
            </button>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="max-h-[100dvh] max-w-[420px] gap-3 overflow-y-auto p-4">
                    <DialogTitle className="text-fg-1 text-base">QR presensi saya</DialogTitle>
                    <DialogDescription className="text-fg-3 text-[13px]">Tunjukkan ke alat pemindai saat masuk dan keluar.</DialogDescription>
                    {data ? (
                        <PresenceQr initial={data} purposes={data.purposes} url={route('pemustaka.presensi.code')} />
                    ) : (
                        <div className="text-fg-3 grid min-h-60 place-items-center text-sm">
                            {failed ? 'QR tidak bisa dimuat. Periksa internet, lalu buka lagi.' : <LoaderCircle className="size-6 animate-spin" />}
                        </div>
                    )}
                </DialogContent>
            </Dialog>
        </>
    );
}
