import AppLogoIcon from '@/components/app-logo-icon';
import InputError from '@/components/input-error';
import { PresenceQr, type PresenceQrData } from '@/components/pemustaka/presence-qr';
import { keepStaffLogin, rememberedStaffLogin, savedStaffPassword } from '@/lib/staff-login';
import { type SharedData } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { Eye, EyeOff, LoaderCircle } from 'lucide-react';
import { useEffect, useState, type FormEventHandler } from 'react';

type LoginForm = {
    email: string;
    password: string;
    remember: boolean;
    device: boolean;
};

interface LoginProps {
    status?: string;
    /** The QR of a phone registered for attendance, shown without signing in. */
    attendance: { name: string; qr: PresenceQrData; purposes: string[] } | null;
}

const field =
    'h-[46px] rounded-md border-[1.5px] border-slate-300 bg-white px-3.5 text-[15px] font-normal text-fg-1 outline-none focus:border-teal-400 dark:bg-slate-800';

/** Split-screen login from Portal Pemustaka.dc.html, for members and library staff alike. */
export default function Login({ status, attendance }: LoginProps) {
    const { data, setData, post, processing, errors, reset } = useForm<LoginForm>({ email: '', password: '', remember: false, device: false });
    const [showPassword, setShowPassword] = useState(false);
    // Read-only until touched: browsers do not autofill read-only fields when the page
    // loads, so a saved login (say the admin's, on the members' page) does not appear by
    // itself. Saved logins are still offered once the field is tapped.
    const [unlocked, setUnlocked] = useState(false);
    const unlock = { readOnly: !unlocked, onPointerDown: () => setUnlocked(true), onFocus: () => setUnlocked(true) };

    // Refill the staff login remembered on this browser, and only that one, so another
    // account saved in the browser still does not appear by itself.
    useEffect(() => {
        const login = rememberedStaffLogin();
        if (!login) return;
        setData((d) => ({ ...d, email: login, remember: true }));
        setUnlocked(true);
        // On an attendance phone the browser's account chooser would cover the QR.
        if (attendance) return;
        savedStaffPassword(login).then((password) => password && setData((d) => (d.email === login ? { ...d, password } : d)));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        const { email, password, remember } = data;
        post(route('login'), {
            onSuccess: (page) => {
                const user = (page.props as unknown as SharedData).auth.user;
                if (user && user.role !== 'pemustaka') keepStaffLogin(remember, email.trim(), password);
            },
            onFinish: () => reset('password'),
        });
    };

    return (
        <div className="text-fg-1 grid min-h-screen bg-slate-50 md:grid-cols-[repeat(auto-fit,minmax(360px,1fr))] dark:bg-slate-900">
            <Head title="Masuk" />
            <div className={`bg-grad-leaf flex-col justify-between gap-8 p-8 text-white md:flex md:p-14 ${attendance ? 'hidden' : 'flex'}`}>
                <Link href={route('home')} className="flex items-center gap-3 text-white">
                    <AppLogoIcon className="size-[46px] flex-none rounded-full bg-white" />
                    <span className="font-display font-extrabold">Perpustakaan Politeknik Agraria</span>
                </Link>
                <div className="flex max-w-[440px] flex-col gap-4">
                    <h1 className="font-display text-[40px] leading-[1.1] font-extrabold">Satu akun untuk perpustakaan</h1>
                    <p className="text-[17px] leading-relaxed">
                        Lihat pinjaman, perpanjang buku, baca e-book, urus bebas pustaka, dan tunjukkan QR presensi tanpa antre di meja sirkulasi.
                    </p>
                </div>
                <span className="text-[13px] text-teal-50">Untuk taruna, dosen, anggota, dan petugas perpustakaan.</span>
            </div>

            <div className="flex flex-col items-center justify-center gap-8 px-6 py-10">
                {attendance && (
                    <div className="w-[min(380px,100%)]">
                        <PresenceQr
                            initial={attendance.qr}
                            purposes={attendance.purposes}
                            url={route('presensi.code')}
                            name={attendance.name}
                            footer={
                                <button
                                    type="button"
                                    onClick={() => router.post(route('presensi.forget'))}
                                    className="cursor-pointer self-start text-xs font-semibold underline"
                                >
                                    Bukan HP Anda? Lepas dari presensi
                                </button>
                            }
                        />
                    </div>
                )}
                <form onSubmit={submit} className="flex w-[min(380px,100%)] flex-col gap-4">
                    <h2 className="font-display text-[26px] font-bold">{attendance ? 'Masuk ke portal' : 'Haloo, silakan masuk'}</h2>
                    {status && <div className="bg-success-soft text-success rounded-md px-3.5 py-2.5 text-sm">{status}</div>}
                    <label htmlFor="email" className="flex flex-col gap-1.5 text-[13px] font-semibold">
                        NIT / NIP
                        <input
                            id="email"
                            type="text"
                            inputMode="numeric"
                            required
                            {...unlock}
                            autoComplete="username"
                            value={data.email}
                            onChange={(e) => setData('email', e.target.value)}
                            placeholder="mis. 20220311"
                            className={`${field} font-mono`}
                        />
                        <InputError message={errors.email} />
                    </label>
                    <label htmlFor="password" className="flex flex-col gap-1.5 text-[13px] font-semibold">
                        Kata sandi
                        <span className="relative flex flex-col">
                            <input
                                id="password"
                                type={showPassword ? 'text' : 'password'}
                                required
                                {...unlock}
                                autoComplete="current-password"
                                value={data.password}
                                onChange={(e) => setData('password', e.target.value)}
                                className={`${field} pr-12`}
                            />
                            <button
                                type="button"
                                onClick={() => setShowPassword((shown) => !shown)}
                                aria-label={showPassword ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi'}
                                aria-pressed={showPassword}
                                title={showPassword ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi'}
                                className="text-fg-3 absolute inset-y-0 right-0 grid w-12 cursor-pointer place-items-center rounded-r-md hover:text-teal-600 focus-visible:text-teal-600 focus-visible:outline-none"
                            >
                                {showPassword ? <EyeOff className="size-[18px]" /> : <Eye className="size-[18px]" />}
                            </button>
                        </span>
                        <InputError message={errors.password} />
                    </label>
                    <label className="text-fg-2 flex items-center gap-2 text-sm">
                        <input
                            type="checkbox"
                            checked={data.remember}
                            onChange={(e) => setData('remember', e.target.checked)}
                            className="size-[18px] accent-teal-500"
                        />
                        Ingat saya
                    </label>
                    {!attendance && (
                        <label className="text-fg-2 flex items-start gap-2 text-sm">
                            <input
                                type="checkbox"
                                checked={data.device}
                                onChange={(e) => setData('device', e.target.checked)}
                                className="mt-0.5 size-[18px] flex-none accent-teal-500"
                            />
                            <span>
                                Gunakan HP ini untuk presensi
                                <span className="text-fg-3 block text-xs">
                                    QR tampil di halaman ini tanpa perlu login. Jangan centang di komputer bersama.
                                </span>
                            </span>
                        </label>
                    )}
                    <button
                        type="submit"
                        disabled={processing}
                        className="shadow-teal flex h-12 cursor-pointer items-center justify-center gap-2 rounded-md bg-teal-400 text-[15px] font-semibold text-white hover:bg-teal-500 disabled:opacity-70"
                    >
                        {processing && <LoaderCircle className="size-4 animate-spin" />}
                        Masuk
                    </button>
                    <span className="text-fg-3 text-center text-[13px]">
                        Belum terdaftar atau lupa kata sandi? Datang ke meja sirkulasi, ya.
                        <span className="mt-1 block">Petugas perpustakaan memakai kata sandi staf.</span>
                    </span>
                </form>
            </div>
        </div>
    );
}
