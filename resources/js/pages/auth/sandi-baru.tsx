import AppLogoIcon from '@/components/app-logo-icon';
import InputError from '@/components/input-error';
import { keepStaffLogin, rememberedStaffLogin } from '@/lib/staff-login';
import { Head, router, useForm } from '@inertiajs/react';
import { KeyRound, LoaderCircle, LogOut } from 'lucide-react';
import { type FormEvent, useState } from 'react';

const field =
    'h-11 rounded-[10px] border-[1.5px] border-slate-300 bg-white px-3 text-sm font-normal text-fg-1 outline-none focus:border-teal-400 dark:bg-slate-900';

/** Library staff still on their starting password choose a new one before anything else opens. */
export default function SandiBaru() {
    const form = useForm({ password: '', password_confirmation: '' });
    const [show, setShow] = useState(false);
    const type = show ? 'text' : 'password';
    const login = rememberedStaffLogin();

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const { password } = form.data;
        form.put(route('sandi.update'), {
            // The login remembered on this browser gets the new password too.
            onSuccess: () => login && keepStaffLogin(true, login, password),
            onFinish: () => form.reset(),
        });
    };

    return (
        <div className="text-fg-1 grid min-h-screen place-items-center bg-slate-50 px-4 py-10 dark:bg-slate-900">
            <Head title="Buat kata sandi baru" />
            <div className="flex w-full flex-col items-center gap-5">
                <AppLogoIcon className="size-14 rounded-full bg-white" />
                <form onSubmit={submit} className="flex w-full max-w-md flex-col gap-4 rounded-xl bg-white p-6 shadow-sm sm:p-8 dark:bg-slate-800">
                    <h1 className="font-display flex items-center gap-2 text-2xl font-bold">
                        <KeyRound className="size-5 text-teal-600" />
                        Buat kata sandi baru
                    </h1>
                    <p className="text-fg-2 text-[15px] leading-relaxed">
                        Anda masih memakai kata sandi awal. Buat kata sandi baru dulu. Kata sandi ini berlaku untuk portal staf dan portal pemustaka.
                    </p>
                    <input type="text" autoComplete="username" value={login} readOnly hidden />
                    <label className="flex flex-col gap-1.5 text-[13px] font-semibold">
                        Kata sandi baru
                        <input
                            id="password"
                            type={type}
                            autoComplete="new-password"
                            value={form.data.password}
                            onChange={(e) => form.setData('password', e.target.value)}
                            required
                            minLength={8}
                            className={field}
                        />
                        <span className="text-fg-3 text-xs font-normal">Minimal 8 karakter. Jangan pakai NIP atau nama diikuti 123.</span>
                        <InputError message={form.errors.password} />
                    </label>
                    <label className="flex flex-col gap-1.5 text-[13px] font-semibold">
                        Ulangi kata sandi baru
                        <input
                            id="password_confirmation"
                            type={type}
                            autoComplete="new-password"
                            value={form.data.password_confirmation}
                            onChange={(e) => form.setData('password_confirmation', e.target.value)}
                            required
                            className={field}
                        />
                    </label>
                    <label className="text-fg-2 flex items-center gap-2 text-sm">
                        <input type="checkbox" checked={show} onChange={(e) => setShow(e.target.checked)} className="size-[18px] accent-teal-500" />
                        Tampilkan kata sandi
                    </label>
                    <button
                        type="submit"
                        disabled={form.processing}
                        className="flex h-11 cursor-pointer items-center justify-center gap-2 rounded-md bg-teal-600 font-semibold text-white hover:bg-teal-700 disabled:opacity-60"
                    >
                        {form.processing && <LoaderCircle className="size-4 animate-spin" />}
                        Simpan kata sandi
                    </button>
                    <button
                        type="button"
                        onClick={() => router.post(route('logout'))}
                        className="text-fg-3 hover:text-fg-1 flex cursor-pointer items-center justify-center gap-1.5 text-sm"
                    >
                        <LogOut className="size-4" />
                        Keluar dulu
                    </button>
                </form>
            </div>
        </div>
    );
}
