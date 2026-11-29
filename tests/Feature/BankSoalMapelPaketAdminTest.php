<?php

use App\Domain\Academic\Models\Subject;
use App\Domain\Identity\Models\User;
use App\Domain\Question\Enums\JenisSoal;
use App\Domain\Question\Enums\StatusPaket;
use App\Domain\Question\Models\Question;
use App\Domain\Question\Models\QuestionMedia;
use App\Domain\Question\Models\QuestionOption;
use App\Domain\Question\Models\QuestionPackage;
use App\Domain\Question\Models\QuestionPackageItem;
use App\Domain\Tenancy\Models\School;
use App\Domain\Tenancy\Services\SchoolResolver;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

beforeEach(function () {
    $this->sekolah = School::factory()->create(['name' => 'SMK Negeri 1']);

    $this->admin = User::factory()->admin()->untukSekolah($this->sekolah)->create([
        'username' => 'paket.admin',
    ]);

    $this->guru = User::factory()->guru()->untukSekolah($this->sekolah)->create([
        'username' => 'paket.guru',
        'name' => 'Guru Paket',
    ]);

    $this->mapel = Subject::factory()->untukSekolah($this->sekolah)->create([
        'code' => 'INF',
        'name' => 'Informatika',
    ]);

    $this->soal = Question::factory()->oleh($this->guru, $this->mapel)
        ->berjenis(JenisSoal::PilihanGanda)
        ->create([
            'title' => 'Konversi Biner',
            'code' => 'Q-1',
        ]);

    $this->paketSiap = QuestionPackage::create([
        'school_id' => $this->sekolah->id,
        'created_by' => $this->guru->id,
        'subject_id' => $this->mapel->id,
        'code' => 'PKT-INF-1',
        'name' => 'UAS Informatika Ganjil',
        'grade_level' => 'X',
        'description' => 'Paket ujian akhir semester',
        'status' => StatusPaket::Siap->value,
    ]);

    QuestionPackageItem::create([
        'school_id' => $this->sekolah->id,
        'question_package_id' => $this->paketSiap->id,
        'question_id' => $this->soal->id,
        'points_override' => 5,
        'position' => 1,
    ]);

    $this->paketDraft = QuestionPackage::create([
        'school_id' => $this->sekolah->id,
        'created_by' => $this->guru->id,
        'subject_id' => $this->mapel->id,
        'code' => 'PKT-INF-2',
        'name' => 'Latihan Harian',
        'grade_level' => 'X',
        'status' => StatusPaket::Draft->value,
    ]);
});

function masukMapelAdmin(TestCase $test, User $user): TestCase
{
    app(SchoolResolver::class)->forget();

    return $test->actingAs($user);
}

it('mengirim daftar paket soal pada laman bank soal per mapel Admin', function () {
    $props = masukMapelAdmin($this, $this->admin)
        ->get("/admin/bank-soal/mapel/{$this->mapel->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Admin/BankSoalMapel'))
        ->viewData('page')['props'];

    expect($props['tab'])->toBe('soal')
        ->and($props['paketJumlah'])->toBe(2)
        ->and($props['paketBaris']['data'])->toHaveCount(2)
        ->and($props['paketTerpilih'])->toBeNull()
        ->and($props)->not->toHaveKey('bolehUbah');
});

it('menyaring paket soal berdasarkan pencarian dan status pada tab paket', function () {
    $props = masukMapelAdmin($this, $this->admin)
        ->get("/admin/bank-soal/mapel/{$this->mapel->id}?tab=paket&paket_cari=UAS&paket_status=siap")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['tab'])->toBe('paket')
        ->and($props['paketBaris']['data'])->toHaveCount(1)
        ->and($props['paketBaris']['data'][0]['nama'])->toBe('UAS Informatika Ganjil')
        ->and($props['paketBaris']['data'][0]['butir'])->toBe(1);
});

it('mengirim detail paket soal beserta daftar butirnya saat satu paket dibuka', function () {
    $props = masukMapelAdmin($this, $this->admin)
        ->get("/admin/bank-soal/mapel/{$this->mapel->id}?tab=paket&paket={$this->paketSiap->id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['paketTerpilih'])->not->toBeNull()
        ->and($props['paketTerpilih']['id'])->toBe($this->paketSiap->id)
        ->and($props['paketTerpilih']['total_poin'])->toEqual(5)
        ->and($props['paketTerpilih']['butir'])->toHaveCount(1)
        ->and($props['paketTerpilih']['butir'][0]['judul'])->toBe('Konversi Biner')
        ->and($props['filter']['paket'])->toBe($this->paketSiap->id);
});

it('tidak membocorkan paket dari mapel lain atau sekolah lain', function () {
    $mapelLain = Subject::factory()->untukSekolah($this->sekolah)->create([
        'code' => 'MTK',
        'name' => 'Matematika',
    ]);

    $paketMapelLain = QuestionPackage::create([
        'school_id' => $this->sekolah->id,
        'created_by' => $this->guru->id,
        'subject_id' => $mapelLain->id,
        'code' => 'PKT-MTK-1',
        'name' => 'UAS Matematika',
        'status' => StatusPaket::Siap->value,
    ]);

    $sekolahLain = School::factory()->create();
    $guruLain = User::factory()->guru()->untukSekolah($sekolahLain)->create(['username' => 'guru.lain']);
    $mapelSekolahLain = Subject::factory()->untukSekolah($sekolahLain)->create(['code' => 'FIS', 'name' => 'Fisika']);

    $paketSekolahLain = QuestionPackage::create([
        'school_id' => $sekolahLain->id,
        'created_by' => $guruLain->id,
        'subject_id' => $mapelSekolahLain->id,
        'code' => 'PKT-FIS-1',
        'name' => 'Paket Sekolah Lain',
        'status' => StatusPaket::Siap->value,
    ]);

    $props1 = masukMapelAdmin($this, $this->admin)
        ->get("/admin/bank-soal/mapel/{$this->mapel->id}?tab=paket&paket={$paketMapelLain->id}")
        ->assertOk()
        ->viewData('page')['props'];

    $props2 = masukMapelAdmin($this, $this->admin)
        ->get("/admin/bank-soal/mapel/{$this->mapel->id}?tab=paket&paket={$paketSekolahLain->id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props1['paketTerpilih'])->toBeNull()
        ->and($props1['filter']['paket'])->toBeNull()
        ->and($props2['paketTerpilih'])->toBeNull()
        ->and($props2['filter']['paket'])->toBeNull();
});

it('membuka pratinjau lengkap paket soal versi Admin tanpa konsol Guru', function () {
    $props = masukMapelAdmin($this, $this->admin)
        ->get("/admin/bank-soal/paket/{$this->paketSiap->id}/pratinjau")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Admin/PaketPratinjau'))
        ->viewData('page')['props'];

    expect($props['paket']['id'])->toBe($this->paketSiap->id)
        ->and($props['paket']['mapel_id'])->toBe($this->mapel->id)
        ->and($props['butir'])->toHaveCount(1)
        ->and($props['butir'][0]['judul'])->toBe('Konversi Biner')
        ->and($props)->not->toHaveKey('bolehUbah');
});

it('mengunduh naskah PDF dan kunci PDF paket soal untuk Admin', function () {
    $soalPdf = masukMapelAdmin($this, $this->admin)
        ->get("/admin/bank-soal/paket/{$this->paketSiap->id}/naskah?mode=soal")
        ->assertOk();

    expect($soalPdf->headers->get('content-type'))->toContain('application/pdf');

    $kunciPdf = masukMapelAdmin($this, $this->admin)
        ->get("/admin/bank-soal/paket/{$this->paketSiap->id}/naskah?mode=kunci")
        ->assertOk();

    expect($kunciPdf->headers->get('content-type'))->toContain('application/pdf');
});

it('menolak pratinjau dan unduh PDF paket milik sekolah lain', function () {
    $sekolahLain = School::factory()->create();
    $guruLain = User::factory()->guru()->untukSekolah($sekolahLain)->create(['username' => 'guru.pdf.lain']);
    $mapelLain = Subject::factory()->untukSekolah($sekolahLain)->create(['code' => 'BIO', 'name' => 'Biologi']);

    $paketLain = QuestionPackage::create([
        'school_id' => $sekolahLain->id,
        'created_by' => $guruLain->id,
        'subject_id' => $mapelLain->id,
        'code' => 'PKT-BIO-1',
        'name' => 'Paket Sekolah Lain',
        'status' => StatusPaket::Siap->value,
    ]);

    masukMapelAdmin($this, $this->admin)
        ->get("/admin/bank-soal/paket/{$paketLain->id}/pratinjau")
        ->assertNotFound();

    masukMapelAdmin($this, $this->admin)
        ->get("/admin/bank-soal/paket/{$paketLain->id}/naskah")
        ->assertNotFound();
});

it('menyematkan gambar lampiran soal dan opsi ke dalam naskah PDF', function () {
    Storage::fake('local');

    $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
    Storage::disk('local')->put('soal/gambar-soal.png', $pngBytes);
    Storage::disk('local')->put('soal/gambar-opsi.png', $pngBytes);

    $opsi = QuestionOption::create([
        'school_id' => $this->sekolah->id,
        'question_id' => $this->soal->id,
        'option_key' => 'a',
        'content_json' => ['teks' => 'Pilihan A'],
        'is_correct' => true,
        'position' => 1,
    ]);

    QuestionMedia::create([
        'school_id' => $this->sekolah->id,
        'question_id' => $this->soal->id,
        'option_id' => null,
        'media_type' => 'gambar',
        'mime_type' => 'image/png',
        'storage_path' => 'soal/gambar-soal.png',
        'nama_asli' => 'gambar-soal.png',
        'ukuran' => strlen($pngBytes),
    ]);

    QuestionMedia::create([
        'school_id' => $this->sekolah->id,
        'question_id' => $this->soal->id,
        'option_id' => $opsi->id,
        'media_type' => 'gambar',
        'mime_type' => 'image/png',
        'storage_path' => 'soal/gambar-opsi.png',
        'nama_asli' => 'gambar-opsi.png',
        'ukuran' => strlen($pngBytes),
    ]);

    $pdf = masukMapelAdmin($this, $this->admin)
        ->get("/admin/bank-soal/paket/{$this->paketSiap->id}/naskah?mode=soal")
        ->assertOk();

    expect($pdf->headers->get('content-type'))->toContain('application/pdf')
        ->and(strlen($pdf->getContent()))->toBeGreaterThan(1000);
});
