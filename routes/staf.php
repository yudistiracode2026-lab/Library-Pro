<?php

use App\Http\Controllers\Staf\AccreditationController;
use App\Http\Controllers\Staf\ActivityController;
use App\Http\Controllers\Staf\Aset\FloorPlanController;
use App\Http\Controllers\Staf\Aset\InventoryController;
use App\Http\Controllers\Staf\Aset\RoomController;
use App\Http\Controllers\Staf\CctvController;
use App\Http\Controllers\Staf\CirculationController;
use App\Http\Controllers\Staf\ClearanceController;
use App\Http\Controllers\Staf\CmsController;
use App\Http\Controllers\Staf\CoverController;
use App\Http\Controllers\Staf\DashboardController;
use App\Http\Controllers\Staf\Master\BookController;
use App\Http\Controllers\Staf\Master\MemberController;
use App\Http\Controllers\Staf\OpnameController;
use App\Http\Controllers\Staf\OvertimeController;
use App\Http\Controllers\Staf\PokController;
use App\Http\Controllers\Staf\PresenceDeskController;
use App\Http\Controllers\Staf\ProcurementController;
use App\Http\Controllers\Staf\ReportController;
use App\Http\Controllers\Staf\SearchMapController;
use App\Http\Controllers\Staf\SettingsController;
use App\Http\Controllers\Staf\VisitController;
use App\Support\StafMenu;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'role:staf'])
    ->prefix('staf')
    ->name('staf.')
    ->group(function () {
        Route::get('/', DashboardController::class)->name('dashboard');

        // E-book file read in the member portal.
        Route::post('buku/{book}/berkas', [BookController::class, 'uploadFile'])->name('buku.file');
        // More copies of a title already catalogued.
        Route::post('buku/{book}/eksemplar', [BookController::class, 'addCopies'])->name('buku.copies');
        // Each copy: inventory number, year, source and donor.
        Route::get('buku/{book}/eksemplar', [BookController::class, 'copies'])->name('buku.copies.index');
        Route::patch('buku/eksemplar/{copy}', [BookController::class, 'updateCopy'])->name('buku.copies.update');
        Route::delete('buku/eksemplar/{copy}', [BookController::class, 'destroyCopy'])->name('buku.copies.destroy');
        // Titles like the one being entered, so it is not catalogued twice.
        Route::get('buku/judul-sama', [BookController::class, 'sameTitle'])->name('buku.same');
        // Name suggestions for the catalogue form (authors, publishers, ...).
        Route::get('buku/saran', [BookController::class, 'suggest'])->name('buku.suggest');
        // QR labels to print and stick in the books, one per copy.
        Route::get('buku/label', [BookController::class, 'labels'])->name('buku.labels');
        Route::get('buku/label/cari', [BookController::class, 'labelSearch'])->name('buku.labels.search');
        // DDC numbers for the title being catalogued.
        Route::get('buku/saran-ddc', [BookController::class, 'ddcSuggestions'])->name('buku.ddc');

        // Master data CRUD, generated from the menu.
        foreach (StafMenu::pages() as $page) {
            if ($page['controller'] === null) {
                continue;
            }

            Route::middleware($page['admin_only'] ? ['role:admin,kepala'] : [])->group(function () use ($page) {
                ['key' => $key, 'path' => $path, 'controller' => $controller] = $page;

                Route::get($path, [$controller, 'index'])->name($key);
                Route::get("{$path}/ekspor", [$controller, 'export'])->name("{$key}.export");
                Route::post($path, [$controller, 'store'])->name("{$key}.store");
                Route::put("{$path}/{record}", [$controller, 'update'])->name("{$key}.update");
                Route::delete("{$path}/{record}", [$controller, 'destroy'])->name("{$key}.destroy");
            });
        }

        // Member portal password back to the NIM/NIP (also makes the account).
        Route::post('pemustaka/{record}/reset-sandi', [MemberController::class, 'resetPassword'])->name('pemustaka.reset-password');
        // A new intake or the staff list from an Excel/CSV file.
        Route::get('pemustaka/impor/templat', [MemberController::class, 'importTemplate'])->name('pemustaka.import-template');
        Route::post('pemustaka/impor', [MemberController::class, 'import'])->name('pemustaka.import');

        Route::controller(CirculationController::class)->prefix('sirkulasi')->name('sirkulasi')->group(function () {
            Route::get('/', 'index')->name('');
            Route::get('cek-eksemplar', 'checkCopy')->name('.check');
            Route::post('pinjam', 'lend')->name('.lend');
            Route::post('kembali/{loan}', 'giveBack')->name('.return');
            Route::post('perpanjang/{loan}', 'extend')->name('.extend');
        });

        Route::controller(VisitController::class)->prefix('kunjungan')->name('kunjungan')->group(function () {
            Route::get('/', 'index')->name('');
            Route::post('/', 'store')->name('.store');
            Route::post('{visit}/keluar', 'checkout')->name('.checkout');
        });

        // The attendance desk: the USB scanner reads the QR in the member's app.
        Route::get('kunjungan/meja', [PresenceDeskController::class, 'show'])->name('kunjungan.desk');
        Route::post('kunjungan/pindai', [PresenceDeskController::class, 'scan'])->name('kunjungan.scan');

        Route::get('pencarian', SearchMapController::class)->name('pencarian');

        Route::controller(ClearanceController::class)->prefix('bebas-pustaka')->name('bebas-pustaka')->group(function () {
            Route::get('/', 'index')->name('');
            Route::get('{clearance}', 'show')->name('.show');
            Route::get('{clearance}/skripsi', 'thesisFile')->name('.skripsi');
            Route::get('{clearance}/surat', 'letter')->name('.surat');
            Route::post('{clearance}/cek-berkas', 'toggleCheck')->name('.check');
            Route::post('{clearance}/acc-skripsi', 'verifyThesis')->name('.thesis');
            Route::post('{clearance}/sumbangan/terima', 'acceptDonation')->name('.donation.accept');
            Route::post('{clearance}/sumbangan/tolak', 'rejectDonation')->name('.donation.reject');
            Route::post('{clearance}/hardcopy', 'receiveHardcopy')->name('.hardcopy');
            Route::post('{clearance}/setujui', 'approve')->name('.approve');
            Route::post('{clearance}/kembalikan', 'sendBack')->name('.send-back');
        });

        Route::controller(RoomController::class)->prefix('aset/ruang')->name('aset.ruang')->group(function () {
            Route::get('/', 'index')->name('');
            Route::put('{room}', 'update')->name('.update');
        });

        // The floor plan editor: rooms, racks and fixtures of each floor.
        Route::middleware('role:admin,kepala')->controller(FloorPlanController::class)->prefix('aset/denah')->name('aset.denah')->group(function () {
            Route::get('/', 'edit')->name('');
            Route::post('/', 'store')->name('.store');
            Route::put('{floor}', 'save')->name('.save');
            Route::delete('{floor}', 'destroy')->name('.destroy');
            Route::get('{floor}/latar', 'background')->name('.background.show');
            Route::post('{floor}/latar', 'uploadBackground')->name('.background.store');
            Route::delete('{floor}/latar', 'destroyBackground')->name('.background.destroy');
        });

        Route::controller(InventoryController::class)->prefix('aset/inventaris')->name('aset.inventaris')->group(function () {
            Route::get('/', 'index')->name('');
            Route::get('ekspor', 'export')->name('.export');
            Route::post('aset', 'storeAsset')->name('.assets.store');
            Route::patch('aset/{asset}', 'updateAsset')->name('.assets.update');
            Route::delete('aset/{asset}', 'destroyAsset')->name('.assets.destroy');
            Route::post('fasilitas', 'addFacility')->name('.facility');
            Route::post('lisensi', 'storeLicense')->name('.licenses.store');
            Route::patch('lisensi/{license}', 'updateLicense')->name('.licenses.update');
            Route::delete('lisensi/{license}', 'destroyLicense')->name('.licenses.destroy');
        });

        // Cover photos taken on a phone, for books entered on a PC.
        Route::get('sampul', [CoverController::class, 'index'])->name('sampul');
        Route::post('sampul/{book}', [CoverController::class, 'store'])->name('sampul.store');
        Route::delete('sampul/{book}', [CoverController::class, 'destroy'])->name('sampul.destroy');

        Route::controller(OpnameController::class)->prefix('opname')->name('opname')->group(function () {
            Route::get('/', 'index')->name('');
            Route::post('mulai', 'start')->name('.start');
            Route::post('cek', 'check')->name('.check');
            Route::post('selesai', 'finish')->name('.finish');
        });

        Route::controller(ProcurementController::class)->prefix('pengadaan')->name('pengadaan')->group(function () {
            Route::get('/', 'index')->name('');
            Route::get('ekspor', 'export')->name('.export');
            Route::post('terbitan/{publication}', 'addNewPublication')->name('.new');
            Route::post('favorit/{book}', 'addFavorite')->name('.favorite');
            Route::post('usulan/{suggestion}/setujui', 'approveSuggestion')->name('.suggestion.approve');
            Route::post('usulan/{suggestion}/tolak', 'rejectSuggestion')->name('.suggestion.reject');
            Route::post('usulan/{suggestion}/batal', 'undoSuggestion')->name('.suggestion.undo');
            Route::post('usulan/{suggestion}/tiba', 'arrived')->name('.suggestion.arrived');
            Route::patch('daftar/{item}', 'updateItem')->name('.item.update');
            Route::delete('daftar/{item}', 'destroyItem')->name('.item.destroy');
            Route::post('ajukan', 'submit')->name('.submit');
        });

        Route::controller(ActivityController::class)->prefix('kegiatan')->name('kegiatan')->group(function () {
            Route::get('/', 'index')->name('');
            Route::get('ekspor', 'export')->name('.export');
            Route::post('/', 'store')->name('.store');
            Route::delete('{log}', 'destroy')->name('.destroy');
        });

        Route::controller(OvertimeController::class)->prefix('lembur')->name('lembur')->group(function () {
            Route::get('/', 'index')->name('');
            Route::get('ekspor', 'export')->name('.export');
            Route::get('surat', 'letter')->name('.letter');
            Route::post('{assignment}/masuk', 'checkIn')->name('.check-in');
            Route::post('{assignment}/keluar', 'checkOut')->name('.check-out');

            Route::middleware('role:admin,kepala')->group(function () {
                Route::post('/', 'store')->name('.store');
                Route::put('{session}', 'update')->name('.update');
                Route::delete('{session}', 'destroy')->name('.destroy');
            });
        });

        Route::controller(CctvController::class)->prefix('cctv')->name('cctv')->group(function () {
            Route::get('/', 'index')->name('');
            Route::post('kejadian', 'storeEvent')->name('.event');
            Route::put('{camera}', 'update')->name('.update');
            Route::post('{camera}/rekam', 'toggleRecording')->name('.recording');
            Route::post('{camera}/sambungan', 'toggleOnline')->name('.online');
        });

        Route::middleware('role:admin,kepala')->controller(AccreditationController::class)->prefix('akreditasi')->name('akreditasi.')->group(function () {
            Route::get('dasbor', 'dashboard')->name('dasbor');
            Route::get('indikator', 'indicators')->name('indikator');
            Route::get('gap', 'gap')->name('gap');
            Route::get('bukti', 'evidence')->name('bukti');
            Route::get('berkas', 'files')->name('berkas');
            Route::patch('indikator/{indicator}', 'updateIndicator')->name('indikator.update');
            Route::post('bukti/{evidence}/unggah', 'uploadEvidence')->name('bukti.upload');
            Route::post('bukti/{evidence}/sahkan', 'approveEvidence')->name('bukti.approve');
            Route::get('bukti/{evidence}/berkas', 'evidenceFile')->name('bukti.file');
            Route::post('snapshot', 'snapshot')->name('snapshot');
            Route::post('berkas/setujui', 'approveSubmission')->name('berkas.approve');
            Route::get('berkas/paket-bukti', 'evidencePackage')->name('berkas.package');
            Route::get('berkas/{type}', 'document')->name('berkas.document');
        });

        Route::middleware('role:admin')->controller(ReportController::class)->prefix('laporan')->name('laporan')->group(function () {
            Route::get('/', 'index')->name('');
            Route::get('unduh/{format}', 'download')->name('.download');
        });

        // Petunjuk Operasional Kegiatan: activity -> account -> detail line, per budget year.
        Route::middleware('role:admin,kepala')->controller(PokController::class)->prefix('pok')->name('pok')->group(function () {
            Route::get('/', 'index')->name('');
            Route::post('kegiatan', 'storeActivity')->name('.activity.store');
            Route::put('kegiatan/{activity}', 'updateActivity')->name('.activity.update');
            Route::delete('kegiatan/{activity}', 'destroyActivity')->name('.activity.destroy');
            Route::post('kegiatan/{activity}/akun', 'storeAccount')->name('.account.store');
            Route::put('akun/{account}', 'updateAccount')->name('.account.update');
            Route::delete('akun/{account}', 'destroyAccount')->name('.account.destroy');
            Route::post('akun/{account}/rincian', 'storeItem')->name('.item.store');
            Route::put('rincian/{item}', 'updateItem')->name('.item.update');
            Route::delete('rincian/{item}', 'destroyItem')->name('.item.destroy');
            Route::post('rincian/{item}/progres', 'storeProgress')->name('.progress.store');
            Route::delete('progres/{progress}', 'destroyProgress')->name('.progress.destroy');
        });

        Route::middleware('role:admin')->controller(CmsController::class)->prefix('cms')->name('cms')->group(function () {
            Route::get('/', 'index')->name('');
            Route::put('konten', 'updateContent')->name('.content');
            Route::post('berita', 'storeNews')->name('.news.store');
            Route::patch('berita/{post}', 'updateNews')->name('.news.update');
            Route::delete('berita/{post}', 'destroyNews')->name('.news.destroy');
        });

        Route::middleware('role:admin')->controller(SettingsController::class)->prefix('pengaturan')->name('pengaturan')->group(function () {
            Route::get('/', 'index')->name('');
            Route::put('/', 'update')->name('.update');
        });
    });
