<?php
/**
 * Halaman Utama Pelanggan — Kala Seduh Slow Bar.
 * Menyediakan alur pemesanan cepat & modern: pilih biji kopi Nusantara,
 * tentukan teknik seduh & fokus karakter rasa, lalu pantau antrean live.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/auth.php';

$currentUser = getCurrentUser();
$flash = consumeFlashMessage();
$dbError = null;
$beans = [];
$methods = [];
$queueOrders = [];

try {
    $pdo = getDbConnection();

    try {
        $beans = $pdo->query(
            'SELECT id, nama_kopi, origin, proses, tasting_notes, stok_gram, harga, harga_per_kg, gambar_url
             FROM biji_kopi
             ORDER BY CASE WHEN stok_gram > 0 THEN 0 ELSE 1 END, id ASC'
        )->fetchAll();
    } catch (PDOException $e) {
        if (isSqlState($e, '42703')) {
            ensureBijiKopiHargaPerKgColumn($pdo);
            $beans = $pdo->query(
                'SELECT id, nama_kopi, origin, proses, tasting_notes, stok_gram, harga, harga_per_kg, gambar_url
                 FROM biji_kopi
                 ORDER BY CASE WHEN stok_gram > 0 THEN 0 ELSE 1 END, id ASC'
            )->fetchAll();
        } else {
            throw $e;
        }
    }
    $beans = syncIndonesianBeansCatalog($pdo, $beans);
    usort(
        $beans,
        static fn(array $a, array $b): int => ((int) $a['stok_gram'] > 0 ? 0 : 1) <=> ((int) $b['stok_gram'] > 0 ? 0 : 1) ?: ((int) $a['id'] <=> (int) $b['id'])
    );

    try {
        $methods = $pdo->query(
            'SELECT id, nama_metode, rasio_kopi_gram, estimasi_menit, biaya_tambahan, stok_porsi
             FROM metode_seduh
             ORDER BY id ASC'
        )->fetchAll();
    } catch (PDOException $e) {
        if (isSqlState($e, '42703')) {
            ensureMetodeSeduhStockColumn($pdo);
            $methods = $pdo->query(
                'SELECT id, nama_metode, rasio_kopi_gram, estimasi_menit, biaya_tambahan, stok_porsi
                 FROM metode_seduh
                 ORDER BY id ASC'
            )->fetchAll();
        } else {
            throw $e;
        }
    }
    $methods = syncExtraDefaultMethods($pdo, $methods);
    $methods = removeColdBrewMethod($pdo, $methods);

    $queueOrders = $pdo->query(
        "SELECT
            p.id,
            p.kode_pesanan,
            p.nama_pelanggan,
            p.nomor_meja,
            p.tipe_sajian,
            p.catatan,
            p.total_harga,
            p.status,
            p.created_at,
            b.nama_kopi,
            b.proses,
            m.nama_metode,
            m.rasio_kopi_gram,
            m.estimasi_menit
         FROM pesanan p
         JOIN biji_kopi b ON b.id = p.biji_kopi_id
         JOIN metode_seduh m ON m.id = p.metode_seduh_id
         WHERE p.status IN ('Menunggu', 'Sedang Diseduh')
            OR (
                p.status = 'Selesai'
                AND (p.created_at AT TIME ZONE 'Asia/Jakarta')::date = (NOW() AT TIME ZONE 'Asia/Jakarta')::date
            )
         ORDER BY
            CASE p.status
                WHEN 'Sedang Diseduh' THEN 1
                WHEN 'Menunggu' THEN 2
                ELSE 3
            END,
            p.created_at DESC
         LIMIT 24"
    )->fetchAll();
} catch (Throwable $e) {
    $dbError = $e->getMessage();
}

$minRatio = 15;
if (!empty($methods)) {
    $ratios = array_map(static fn(array $m): int => (int) $m['rasio_kopi_gram'], $methods);
    $minRatio = min($ratios);
}

$minCupPrice = 18000;
if (!empty($beans)) {
    $prices = array_map(static fn(array $b): int => (int) $b['harga'], $beans);
    $minCupPrice = min($prices);
}

$featuredBean = null;
foreach ($beans as $b) {
    if ((int) $b['stok_gram'] >= $minRatio) {
        $featuredBean = $b;
        break;
    }
}
if ($featuredBean === null && !empty($beans)) {
    $featuredBean = $beans[0];
}

$groupedQueue = [
    'Menunggu'       => [],
    'Sedang Diseduh' => [],
    'Selesai'        => [],
];
foreach ($queueOrders as $ord) {
    $st = (string) $ord['status'];
    if (isset($groupedQueue[$st])) {
        $groupedQueue[$st][] = $ord;
    }
}
$activeQueueCount = count($groupedQueue['Menunggu']) + count($groupedQueue['Sedang Diseduh']);

$prosesList = ['Natural', 'Washed', 'Honey', 'Anaerobic'];
$prosesCounts = array_fill_keys($prosesList, 0);
foreach ($beans as $b) {
    $p = (string) $b['proses'];
    if (isset($prosesCounts[$p])) {
        $prosesCounts[$p]++;
    }
}

$classifyBeanMoods = static function (string $tastingNotes): array {
    $lower = strtolower($tastingNotes);
    $moods = [];
    if (preg_match('/citrus|orange|lemon|lime|grapefruit|lychee|berry|plum/', $lower) === 1) {
        $moods[] = 'citrus';
    }
    if (preg_match('/jasmine|floral|tea|peach|bergamot/', $lower) === 1) {
        $moods[] = 'floral';
    }
    if (preg_match('/caramel|sugar|honey|vanilla|sweet/', $lower) === 1) {
        $moods[] = 'sweet';
    }
    if (preg_match('/chocolate|cocoa|almond|nut|cedar|spice|herbal/', $lower) === 1) {
        $moods[] = 'choco';
    }
    return empty($moods) ? ['sweet'] : $moods;
};

$beansJson = json_encode(
    array_map(static fn(array $b): array => [
        'id'             => (int) $b['id'],
        'nama_kopi'      => (string) $b['nama_kopi'],
        'origin'         => (string) $b['origin'],
        'proses'         => (string) $b['proses'],
        'tasting_notes'  => (string) $b['tasting_notes'],
        'stok_gram'      => (int) $b['stok_gram'],
        'harga'          => (int) $b['harga'],
        'harga_per_kg'   => (int) ($b['harga_per_kg'] ?? 250000),
        'gambar_url'     => resolveBeanImageUrl((string) $b['gambar_url']),
        'flavor_targets' => buildBeanFlavorTargets((string) $b['tasting_notes'], (string) $b['proses']),
        'moods'          => $classifyBeanMoods((string) $b['tasting_notes']),
    ], $beans),
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE
);

$methodsJson = json_encode(
    array_map(static function (array $m): array {
        $profile = getMethodProfile((string) $m['nama_metode']);
        return [
            'id'                     => (int) $m['id'],
            'nama_metode'            => (string) $m['nama_metode'],
            'rasio_kopi_gram'        => (int) $m['rasio_kopi_gram'],
            'estimasi_menit'         => (int) $m['estimasi_menit'],
            'biaya_tambahan'         => (int) $m['biaya_tambahan'],
            'stok_porsi'             => $m['stok_porsi'] !== null ? (int) $m['stok_porsi'] : null,
            'supports_flavor_tuning' => methodSupportsFlavorTuning((string) $m['nama_metode']),
            'tuning_notice'          => getMethodFlavorTuningNotice((string) $m['nama_metode']),
            'kategori'               => $profile['kategori'],
            'dampak_badge'           => $profile['dampak_badge'],
            'perbedaan'              => $profile['perbedaan'],
            'pengaruh_rasa'          => $profile['pengaruh_rasa'],
        ];
    }, $methods),
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE
);

$pageTitle = 'Kala Seduh — Night Slow Bar & Manual Brew Nusantara';
require __DIR__ . '/partials/head.php';
?>
<body class="bg-cream text-espresso antialiased min-h-screen flex flex-col selection:bg-terracotta/20 selection:text-espresso">
  <!-- Header Navigasi Minimalis Modern -->
  <header class="sticky top-0 z-40 w-full bg-surface/95 backdrop-blur-md border-b border-sand/90">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-10 h-[72px] flex items-center justify-between gap-3">
      <a href="/" class="flex items-center gap-3 shrink-0">
        <div class="w-10 h-10 rounded-xl bg-espresso text-cream flex items-center justify-center shadow-sm">
          <span class="material-symbols-outlined text-[21px]">coffee_maker</span>
        </div>
        <div class="flex flex-col">
          <span class="text-lg font-extrabold tracking-tight text-espresso leading-none">Kala Seduh</span>
          <span class="font-mono-tech text-[10px] uppercase tracking-[0.16em] text-outline font-medium mt-1">Night Slow Bar • 18.00</span>
        </div>
      </a>

      <nav class="hidden md:flex items-center gap-1 p-1 rounded-full bg-surface-low border border-sand" id="main-nav">
        <a href="#katalog-biji" class="nav-link px-4 py-1.5 rounded-full text-xs font-semibold bg-espresso text-cream transition-all whitespace-nowrap">Menu Beans</a>
        <a href="#teknik-seduh" class="nav-link px-4 py-1.5 rounded-full text-xs font-semibold text-muted hover:text-espresso transition-all whitespace-nowrap">Teknik Seduh</a>
        <a href="#antrean-section" class="nav-link px-4 py-1.5 rounded-full text-xs font-semibold text-muted hover:text-espresso transition-all whitespace-nowrap">Antrean Live</a>
        <a href="#filosofi-section" class="nav-link px-4 py-1.5 rounded-full text-xs font-semibold text-muted hover:text-espresso transition-all whitespace-nowrap">Etiket Seduh</a>
      </nav>

      <div class="flex items-center gap-2 shrink-0">
        <a
          href="#antrean-section"
          class="hidden lg:inline-flex items-center gap-1.5 px-3 py-2 rounded-full bg-sage-soft border border-[#C2D6CD] text-sage-text text-xs font-bold transition-colors hover:bg-[#dcebe4]"
          title="Lihat antrean seduh bar saat ini"
        >
          <span class="w-2 h-2 rounded-full bg-sage-text animate-pulse"></span>
          <span class="tabular-nums"><span id="nav-active-count"><?= $activeQueueCount ?></span> Antre</span>
        </a>

        <button
          type="button"
          onclick="openOrderDrawer()"
          class="inline-flex items-center gap-1.5 px-4 py-2 rounded-full bg-terracotta hover:bg-terracotta-dark text-white text-xs font-bold tracking-wide transition-colors shadow-sm whitespace-nowrap"
        >
          <span class="material-symbols-outlined text-[16px]">bolt</span>
          <span>Pesan Kopi</span>
        </button>

        <?php if ($currentUser !== null): ?>
          <a href="/admin" class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-full bg-espresso hover:bg-[#332620] text-cream text-xs font-semibold transition-colors whitespace-nowrap">
            <span class="material-symbols-outlined text-[15px]">dashboard</span>
            <span class="hidden sm:inline"><?= e($currentUser['username']) ?></span>
          </a>
        <?php else: ?>
          <a href="/login" class="inline-flex items-center justify-center sm:justify-start gap-1.5 px-3 sm:px-3.5 py-2 rounded-full bg-surface-low hover:bg-surface-mid text-espresso border border-sand text-xs font-semibold transition-colors whitespace-nowrap" title="Login Barista & Admin">
            <span class="material-symbols-outlined text-[16px]">person</span>
            <span class="hidden sm:inline">Barista</span>
          </a>
        <?php endif; ?>
      </div>
    </div>

    <!-- Navigasi Ringkas Mobile -->
    <div class="md:hidden border-t border-sand/80 bg-surface-low/95 px-4 py-2 flex items-center gap-2 overflow-x-auto no-scrollbar text-xs font-semibold">
      <a href="#katalog-biji" class="px-3 py-1 rounded-full bg-espresso text-cream whitespace-nowrap">Menu Beans</a>
      <a href="#teknik-seduh" class="px-3 py-1 rounded-full bg-paper border border-sand text-muted whitespace-nowrap">Teknik Seduh</a>
      <a href="#antrean-section" class="px-3 py-1 rounded-full bg-paper border border-sand text-muted whitespace-nowrap">Antrean (<span id="mobile-active-count"><?= $activeQueueCount ?></span>)</a>
      <a href="#filosofi-section" class="px-3 py-1 rounded-full bg-paper border border-sand text-muted whitespace-nowrap">Etiket</a>
    </div>
  </header>

  <!-- Strip Info Jam Buka Ringkas -->
  <div class="w-full bg-espresso text-cream/90 py-2 px-4 text-center">
    <p class="text-[11px] sm:text-xs font-medium flex items-center justify-center gap-2 flex-wrap">
      <span class="inline-block w-1.5 h-1.5 rounded-full bg-terracotta animate-pulse"></span>
      <span>Buka Tiap Hari <strong class="text-white">18.00 – 21.00 WIB</strong> <span class="text-cream/60">(Sabtu s.d. 23.55 Last Order)</span> • 100% Single Origin Nusantara</span>
    </p>
  </div>

  <main class="flex-1 w-full pb-24">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-10 pt-8 sm:pt-10 space-y-14 sm:space-y-16">

      <?php if ($flash !== null): ?>
        <?php
          $flashClasses = match ($flash['type']) {
              'success' => 'bg-sage-soft border-[#C2D6CD] text-sage-text',
              'error'   => 'bg-[#FFEBEE] border-[#F5C6CB] text-[#93000A]',
              default   => 'bg-surface-mid border-sand text-espresso',
          };
        ?>
        <div class="px-5 py-3.5 rounded-2xl border text-sm font-medium flex items-center gap-2.5 <?= $flashClasses ?>">
          <span class="material-symbols-outlined text-[20px]">
            <?= $flash['type'] === 'success' ? 'check_circle' : ($flash['type'] === 'error' ? 'error' : 'info') ?>
          </span>
          <span><?= e($flash['message']) ?></span>
        </div>
      <?php endif; ?>

      <?php if ($dbError !== null): ?>
        <div class="bg-[#FFEBEE] border border-[#F5C6CB] text-[#93000A] rounded-2xl p-6 space-y-2">
          <div class="flex items-center gap-2 font-bold">
            <span class="material-symbols-outlined">database</span>
            <span>Koneksi Database Supabase Belum Tersambung</span>
          </div>
          <p class="text-sm"><?= e($dbError) ?></p>
          <p class="text-xs opacity-90">
            Pastikan <code class="px-1.5 py-0.5 rounded bg-white/70 font-mono-tech">database.sql</code> sudah diimpor dan variabel <code class="px-1.5 py-0.5 rounded bg-white/70 font-mono-tech">DB_HOST / DB_PORT / DB_NAME / DB_USER / DB_PASS</code> aktif.
          </p>
        </div>
      <?php endif; ?>

      <!-- =================================================================== -->
      <!-- SECTION 1: HERO MODERN SLOW BAR                                     -->
      <!-- =================================================================== -->
      <section class="grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-10 items-center">
        <div class="lg:col-span-6 space-y-5">
          <div class="inline-flex items-center gap-2 px-3.5 py-1.5 rounded-full bg-paper border border-sand shadow-xs">
            <span class="w-2 h-2 rounded-full bg-terracotta"></span>
            <span class="font-mono-tech text-[11px] font-semibold uppercase tracking-wider text-muted">Craft Slow Bar • Batch Seduh Mandiri</span>
          </div>

          <h1 class="text-4xl sm:text-5xl lg:text-[56px] font-extrabold text-espresso leading-[1.06] tracking-tight">
            Ngopi Pelan,<br />
            <span class="font-editorial italic font-normal text-terracotta text-[1.12em]">Rasa Maksimal.</span>
          </h1>

          <p class="text-sm sm:text-base text-muted leading-relaxed max-w-xl">
            Pilih biji kopi lokal Nusantara favoritmu, sesuaikan fokus rasa &amp; suhu seduh manualnya dalam hitungan detik, lalu pantau antrean racikan barista secara live.
          </p>

          <!-- Telemetry Specs Pill Strip -->
          <div class="grid grid-cols-3 gap-2.5 max-w-lg pt-1">
            <div class="px-3.5 py-2.5 rounded-2xl bg-paper border border-sand">
              <span class="block text-[10px] uppercase tracking-wider text-outline font-semibold">Mulai Dari</span>
              <span class="font-mono-tech text-sm sm:text-base font-bold text-espresso"><?= e(formatRupiah($minCupPrice)) ?></span>
            </div>
            <div class="px-3.5 py-2.5 rounded-2xl bg-paper border border-sand">
              <span class="block text-[10px] uppercase tracking-wider text-outline font-semibold">Suhu Presisi</span>
              <span class="font-mono-tech text-sm sm:text-base font-bold text-espresso">87°C–93°C</span>
            </div>
            <div class="px-3.5 py-2.5 rounded-2xl bg-paper border border-sand">
              <span class="block text-[10px] uppercase tracking-wider text-outline font-semibold">Asal Beans</span>
              <span class="font-mono-tech text-sm sm:text-base font-bold text-espresso"><?= count($beans) ?> Nusantara</span>
            </div>
          </div>

          <!-- Action Buttons -->
          <div class="flex flex-wrap items-center gap-3 pt-1">
            <a href="#katalog-biji" class="inline-flex items-center gap-2 px-6 py-3.5 rounded-full bg-espresso hover:bg-terracotta text-cream text-sm font-bold transition-colors shadow-sm">
              <span>Pilih Beans &amp; Pesan</span>
              <span class="material-symbols-outlined text-[18px]">arrow_downward</span>
            </a>
            <?php if ($featuredBean !== null): ?>
              <button
                type="button"
                onclick="openOrderDrawer(<?= (int) $featuredBean['id'] ?>)"
                class="inline-flex items-center gap-2 px-5 py-3.5 rounded-full bg-paper hover:bg-surface-mid text-espresso border border-sand text-sm font-bold transition-colors"
              >
                <span class="material-symbols-outlined text-[17px] text-terracotta">bolt</span>
                <span>1-Klik Kurasi Hari Ini</span>
              </button>
            <?php endif; ?>
            <a href="#antrean-section" class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-full text-xs font-bold text-sage-text hover:bg-sage-soft transition-colors">
              <span class="w-2 h-2 rounded-full bg-sage-text animate-pulse"></span>
              <span><span id="hero-active-count"><?= $activeQueueCount ?></span> Antrean Aktif →</span>
            </a>
          </div>
        </div>

        <!-- Hero Visual Spotlight Card -->
        <div class="lg:col-span-6">
          <?php $heroImg = resolveBeanImageUrl($featuredBean['gambar_url'] ?? null); ?>
          <div class="relative rounded-3xl overflow-hidden bg-espresso-dark border border-sand shadow-ambient">
            <div class="relative h-[360px] sm:h-[430px] w-full bg-[radial-gradient(circle_at_center,#3B281E_0%,#120C09_100%)] overflow-hidden">
              <img
                src="<?= e($heroImg) ?>"
                alt="<?= e($featuredBean['nama_kopi'] ?? 'Beans Kala Seduh') ?>"
                fetchpriority="high"
                decoding="async"
                class="relative z-10 w-full h-full object-contain"
                onerror="this.style.display='none'"
              />
              <div class="absolute inset-0 z-20 bg-gradient-to-t from-espresso-dark via-espresso-dark/35 to-transparent pointer-events-none"></div>

              <div class="absolute top-4 left-4 right-4 z-30 flex items-center justify-between gap-2 flex-wrap">
                <span class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-white/95 text-espresso text-[11px] font-bold uppercase tracking-wider shadow-sm">
                  <span class="w-2 h-2 rounded-full bg-terracotta animate-pulse"></span>
                  Barista Pick • Nusantara
                </span>
                <?php if ($featuredBean !== null): ?>
                  <span
                    id="hero-featured-stock"
                    data-featured-id="<?= (int) $featuredBean['id'] ?>"
                    class="px-3 py-1 rounded-full bg-espresso/90 text-cream font-mono-tech text-xs font-semibold tabular-nums shadow-sm border border-white/15"
                  >
                    Tersedia • <?= (int) $featuredBean['stok_gram'] ?>g
                  </span>
                <?php endif; ?>
              </div>

              <div class="absolute bottom-0 left-0 right-0 z-30 p-5 sm:p-6 text-cream space-y-2.5">
                <?php if ($featuredBean !== null): ?>
                  <span class="font-mono-tech text-[11px] uppercase tracking-wider text-[#E6CEC2] block">
                    <?= e($featuredBean['origin']) ?> • <?= e($featuredBean['proses']) ?>
                  </span>
                  <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-3">
                    <div>
                      <h2 class="text-2xl sm:text-3xl font-extrabold text-white tracking-tight">
                        <?= e($featuredBean['nama_kopi']) ?>
                      </h2>
                      <p class="text-xs text-[#DAC2B5] mt-1">
                        Cup <strong class="text-white font-mono-tech"><?= e(formatRupiah((int) $featuredBean['harga'])) ?></strong>
                        <span class="opacity-70 mx-1">•</span>
                        Beans <?= e(formatRupiah((int) ($featuredBean['harga_per_kg'] ?? 250000))) ?>/kg
                      </p>
                    </div>
                    <button
                      type="button"
                      onclick="openOrderDrawer(<?= (int) $featuredBean['id'] ?>)"
                      class="inline-flex items-center justify-center gap-1.5 px-4 py-2.5 rounded-full bg-terracotta hover:bg-terracotta-dark text-white text-xs font-bold transition-colors shadow-sm shrink-0"
                    >
                      <span>Seduh Ini</span>
                      <span class="material-symbols-outlined text-[16px]">arrow_forward</span>
                    </button>
                  </div>
                <?php else: ?>
                  <h2 class="font-editorial text-3xl text-white">Kala Seduh Slow Bar</h2>
                  <p class="text-sm text-[#DAC2B5]">Single origin Nusantara pilihan diseduh manual untuk Anda.</p>
                <?php endif; ?>
              </div>
            </div>
          </div>
        </div>
      </section>

      <!-- =================================================================== -->
      <!-- SECTION 2: KATALOG BEANS (LANGKAH 1 + FILTER MOOD RASA)             -->
      <!-- =================================================================== -->
      <section id="katalog-biji" class="scroll-mt-24 space-y-5">
        <div class="flex flex-col md:flex-row md:items-end justify-between gap-4">
          <div class="space-y-1">
            <span class="font-mono-tech text-[11px] font-bold uppercase tracking-wider text-terracotta block">Step 01 • Pilih Beans</span>
            <h2 class="text-2xl sm:text-4xl font-extrabold text-espresso tracking-tight">
              Mau Kopi Seperti Apa Malam Ini?
            </h2>
            <p class="text-sm text-muted max-w-2xl">
              Tap langsung karakter rasa untuk langsung pesan, atau filter sesuai mood rasa &amp; proses pasca-panen.
            </p>
          </div>

          <div class="relative w-full md:w-80 shrink-0">
            <span class="material-symbols-outlined text-[18px] text-outline absolute left-4 top-1/2 -translate-y-1/2">search</span>
            <input
              type="text"
              id="bean-search-input"
              oninput="applyCatalogFilters()"
              placeholder="Cari nama kopi, daerah, atau rasa..."
              class="w-full h-11 pl-11 pr-4 rounded-full bg-paper border border-sand text-sm text-espresso placeholder:text-outline focus:outline-none focus:border-espresso focus:ring-2 focus:ring-espresso/10 transition"
            />
          </div>
        </div>

        <!-- Bar Filter Mood Rasa & Proses -->
        <div class="bg-paper border border-sand rounded-2xl p-3.5 sm:p-4 space-y-3 shadow-xs">
          <div class="flex flex-wrap items-center justify-between gap-2.5">
            <div class="flex items-center gap-1.5 overflow-x-auto no-scrollbar pb-0.5" id="mood-filter-container">
              <span class="text-[11px] font-bold uppercase tracking-wider text-outline mr-1 whitespace-nowrap">Vibe Rasa:</span>
              <button type="button" onclick="setMoodFilter('all')" data-mood="all" class="mood-tab px-3 py-1.5 rounded-full bg-terracotta text-white text-xs font-bold transition-colors whitespace-nowrap">Semua Rasa</button>
              <button type="button" onclick="setMoodFilter('citrus')" data-mood="citrus" class="mood-tab px-3 py-1.5 rounded-full bg-surface-low border border-sand hover:bg-surface-mid text-espresso text-xs font-semibold transition-colors whitespace-nowrap">Segar &amp; Citrus</button>
              <button type="button" onclick="setMoodFilter('floral')" data-mood="floral" class="mood-tab px-3 py-1.5 rounded-full bg-surface-low border border-sand hover:bg-surface-mid text-espresso text-xs font-semibold transition-colors whitespace-nowrap">Floral &amp; Teh</button>
              <button type="button" onclick="setMoodFilter('sweet')" data-mood="sweet" class="mood-tab px-3 py-1.5 rounded-full bg-surface-low border border-sand hover:bg-surface-mid text-espresso text-xs font-semibold transition-colors whitespace-nowrap">Manis Karamel</button>
              <button type="button" onclick="setMoodFilter('choco')" data-mood="choco" class="mood-tab px-3 py-1.5 rounded-full bg-surface-low border border-sand hover:bg-surface-mid text-espresso text-xs font-semibold transition-colors whitespace-nowrap">Cokelat &amp; Bold</button>
            </div>
            <span id="catalog-count-label" class="font-mono-tech text-xs text-outline font-semibold whitespace-nowrap">
              Menampilkan <?= count($beans) ?> dari <?= count($beans) ?> varian
            </span>
          </div>

          <div class="pt-2.5 border-t border-sand/70 flex flex-wrap items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-1.5" id="filter-container">
              <span class="text-[11px] font-bold uppercase tracking-wider text-outline mr-1 whitespace-nowrap">Proses:</span>
              <button type="button" onclick="setProcessFilter('all')" data-proses="all" class="filter-tab px-3 py-1 rounded-full bg-espresso text-cream text-xs font-semibold transition-colors whitespace-nowrap">
                Semua (<?= count($beans) ?>)
              </button>
              <?php foreach ($prosesList as $prosesName): ?>
                <button type="button" onclick="setProcessFilter('<?= e($prosesName) ?>')" data-proses="<?= e($prosesName) ?>" class="filter-tab px-3 py-1 rounded-full bg-surface-low border border-sand hover:bg-surface-mid text-espresso text-xs font-semibold transition-colors whitespace-nowrap">
                  <?= e($prosesName) ?> (<?= $prosesCounts[$prosesName] ?>)
                </button>
              <?php endforeach; ?>
            </div>

            <button
              type="button"
              onclick="toggleProcessGuidePanel()"
              id="btn-toggle-process-guide"
              class="inline-flex items-center gap-1 px-3 py-1 rounded-full bg-terracotta-soft text-[#8F3F27] text-xs font-bold hover:bg-[#f6ded5] transition-colors whitespace-nowrap"
            >
              <span class="material-symbols-outlined text-[15px]">help</span>
              <span>Apa beda tiap proses?</span>
              <span class="material-symbols-outlined text-[15px]" id="icon-toggle-process-guide">expand_more</span>
            </button>
          </div>

          <div id="proses-guide-panel" class="hidden pt-2 border-t border-sand/70 space-y-2">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <span class="text-xs font-bold text-espresso" id="proses-guide-title">Natural, Washed, Honey &amp; Anaerobic</span>
              <span class="text-[11px] text-muted" id="proses-guide-subtitle">Metode pasca-panen memengaruhi tingkat manis, keasaman, dan ketebalan rasa beans.</span>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2.5" id="proses-guide-grid">
              <?php foreach (getAllProcessProfiles() as $pName => $pDetail): ?>
                <button
                  type="button"
                  onclick="setProcessFilter('<?= e($pName) ?>')"
                  data-guide-proses="<?= e($pName) ?>"
                  class="proses-guide-card text-left p-3 rounded-xl bg-surface-low border border-sand hover:border-espresso/40 transition-all space-y-1"
                >
                  <span class="text-xs font-bold text-espresso block"><?= e($pDetail['judul']) ?></span>
                  <p class="text-[11px] text-muted leading-snug"><?= e($pDetail['cara_proses']) ?></p>
                  <p class="text-[11px] text-espresso/90 leading-snug"><strong class="text-terracotta">Rasa:</strong> <?= e($pDetail['karakter_rasa']) ?></p>
                </button>
              <?php endforeach; ?>
            </div>
          </div>
        </div>

        <?php if (empty($beans)): ?>
          <div class="bg-paper border border-sand rounded-2xl p-10 text-center text-muted">
            Belum ada data biji kopi di katalog. Silakan tambahkan melalui Dashboard Admin.
          </div>
        <?php else: ?>
          <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6" id="beans-grid">
            <?php foreach ($beans as $bean): ?>
              <?php
                $beanId = (int) $bean['id'];
                $stok = (int) $bean['stok_gram'];
                $isOut = $stok < $minRatio;
                $isLow = !$isOut && $stok < 100;
                $cardMoods = $classifyBeanMoods((string) $bean['tasting_notes']);
                $cardProcessProfile = getProcessProfile((string) $bean['proses']);
                $cardFlavorTargets = buildBeanFlavorTargets((string) $bean['tasting_notes'], (string) $bean['proses']);
              ?>
              <article
                class="bean-card group bg-paper border border-sand rounded-2xl overflow-hidden shadow-xs hover:shadow-ambient hover:-translate-y-0.5 hover:border-[#CEC4B4] transition-all duration-300 flex flex-col justify-between h-full"
                data-bean-id="<?= $beanId ?>"
                data-proses="<?= e($bean['proses']) ?>"
                data-moods="<?= e(implode(',', $cardMoods)) ?>"
                data-search="<?= e(strtolower($bean['nama_kopi'] . ' ' . $bean['origin'] . ' ' . $bean['tasting_notes'] . ' ' . $bean['proses'])) ?>"
              >
                <div class="flex-1 flex flex-col">
                  <!-- Gambar Beans Utuh -->
                  <?php $beanImgUrl = resolveBeanImageUrl((string) $bean['gambar_url']); ?>
                  <div class="relative aspect-[4/3] w-full bg-[radial-gradient(circle_at_center,#3B281E_0%,#120C09_100%)] overflow-hidden">
                    <img
                      src="<?= e($beanImgUrl) ?>"
                      alt="<?= e($bean['nama_kopi']) ?>"
                      class="relative z-10 w-full h-full object-contain group-hover:scale-[1.03] transition-transform duration-300"
                      loading="lazy"
                      decoding="async"
                      onerror="this.style.display='none'"
                    />
                    <div class="absolute inset-x-0 top-0 z-20 h-14 bg-gradient-to-b from-espresso-dark/40 to-transparent pointer-events-none"></div>
                    <div class="absolute top-3 left-3 z-30">
                      <span class="px-2.5 py-1 rounded-full bg-white/95 text-espresso font-mono-tech text-[10px] font-bold uppercase tracking-wider border border-sand shadow-xs">
                        <?= e($bean['proses']) ?>
                      </span>
                    </div>
                    <div class="absolute top-3 right-3 z-30">
                      <span
                        id="stock-badge-<?= $beanId ?>"
                        class="px-2.5 py-1 rounded-full font-mono-tech text-[11px] font-semibold border shadow-xs <?= $isOut ? 'bg-[#FFEBEE] text-[#93000A] border-[#F5C6CB]' : ($isLow ? 'bg-terracotta-soft text-[#8F3F27] border-[#F3D1C4]' : 'bg-white/95 text-espresso border-sand') ?>"
                      >
                        <?= $isOut ? 'Habis (0g)' : ($isLow ? 'Menipis • ' . $stok . 'g' : number_format($stok, 0, ',', '.') . 'g') ?>
                      </span>
                    </div>
                  </div>

                  <!-- Info Kopi -->
                  <div class="p-5 flex-1 flex flex-col justify-between gap-4">
                    <div class="space-y-3">
                      <div>
                        <span class="font-mono-tech text-[11px] text-outline block uppercase tracking-wide"><?= e($bean['origin']) ?></span>
                        <h3 class="text-xl font-extrabold text-espresso group-hover:text-terracotta transition-colors leading-snug mt-0.5">
                          <?= e($bean['nama_kopi']) ?>
                        </h3>
                        <p class="text-[11px] text-muted mt-1 leading-snug">
                          <strong class="text-espresso"><?= e($cardProcessProfile['judul']) ?>:</strong> <?= e($cardProcessProfile['karakter_rasa']) ?>
                        </p>
                      </div>

                      <!-- 1-Tap Flavor & Temp Chips -->
                      <div class="space-y-1.5">
                        <span class="block text-[10px] font-bold uppercase tracking-wider text-outline">
                          Tonjolkan rasa (manual brew):
                        </span>
                        <div class="flex flex-wrap gap-1.5">
                          <?php foreach ($cardFlavorTargets as $ft): ?>
                            <button
                              type="button"
                              <?= $isOut ? 'disabled' : '' ?>
                              onclick="openOrderDrawer(<?= $beanId ?>, null, <?= e(json_encode($ft['rasa'])) ?>)"
                              title="<?= e($ft['penjelasan']) ?>"
                              class="bean-flavor-btn-<?= $beanId ?> px-2.5 py-1 rounded-full bg-surface-low border border-sand text-xs text-espresso transition-colors inline-flex items-center gap-1 <?= $isOut ? 'opacity-50 cursor-not-allowed' : 'hover:border-terracotta hover:bg-terracotta-soft/70' ?>"
                            >
                              <span class="font-semibold"><?= e($ft['rasa']) ?></span>
                              <span class="font-mono-tech text-[10px] font-bold text-terracotta">• <?= (int) $ft['suhu'] ?>°C</span>
                            </button>
                          <?php endforeach; ?>
                        </div>
                      </div>
                    </div>

                    <div class="flex items-center justify-between text-[11px] text-muted pt-1">
                      <span>Estimasi seduh (<?= (int) $minRatio ?>g/cup)</span>
                      <strong class="font-mono-tech text-espresso" id="cup-est-<?= $beanId ?>">
                        ≈ <?= intdiv($stok, max(1, $minRatio)) ?> cangkir
                      </strong>
                    </div>
                  </div>
                </div>

                <!-- Harga & CTA -->
                <div class="px-5 py-4 flex items-center justify-between gap-3 border-t border-sand/80 bg-surface">
                  <div class="min-w-0">
                    <div class="flex items-baseline gap-1">
                      <span class="text-lg font-extrabold text-espresso tabular-nums"><?= e(formatRupiah((int) $bean['harga'])) ?></span>
                      <span class="text-[11px] text-outline font-medium">/ cup</span>
                    </div>
                    <span class="text-[11px] text-muted block tabular-nums">
                      Beans <?= e(formatRupiah((int) ($bean['harga_per_kg'] ?? 250000))) ?>/kg
                    </span>
                  </div>
                  <button
                    type="button"
                    id="btn-order-bean-<?= $beanId ?>"
                    onclick="openOrderDrawer(<?= $beanId ?>)"
                    <?= $isOut ? 'disabled' : '' ?>
                    class="px-5 py-2.5 rounded-full text-xs font-bold tracking-wide transition-colors inline-flex items-center gap-1.5 whitespace-nowrap <?= $isOut ? 'bg-surface-mid text-outline cursor-not-allowed' : 'bg-espresso hover:bg-terracotta text-cream shadow-xs' ?>"
                  >
                    <span><?= $isOut ? 'Habis' : 'Pilih' ?></span>
                    <span class="material-symbols-outlined text-[15px]">arrow_forward</span>
                  </button>
                </div>
              </article>
            <?php endforeach; ?>
          </div>
          <p id="empty-filter-msg" class="hidden text-center text-sm text-muted py-10 bg-paper border border-sand rounded-2xl">
            Tidak ada beans yang cocok dengan filter mood/pencarianmu. Coba klik "Semua Rasa".
          </p>
        <?php endif; ?>
      </section>

      <!-- =================================================================== -->
      <!-- SECTION 3: TEKNIK PENYEDUHAN (LANGKAH 2)                            -->
      <!-- =================================================================== -->
      <section id="teknik-seduh" class="scroll-mt-24 space-y-5">
        <div class="flex flex-col lg:flex-row lg:items-end justify-between gap-4">
          <div class="space-y-1">
            <span class="font-mono-tech text-[11px] font-bold uppercase tracking-wider text-terracotta block">Step 02 • Alat &amp; Sajian</span>
            <h2 class="text-2xl sm:text-4xl font-extrabold text-espresso tracking-tight">Pilih Teknik Penyeduhan</h2>
            <p class="text-sm text-muted max-w-2xl">
              Setiap alat mengekstrak karakter berbeda — dari pour-over yang bersih hingga espresso &amp; susu creamy.
            </p>
          </div>
          <div class="px-4 py-2.5 rounded-2xl bg-paper border border-sand text-xs text-muted flex items-center gap-2.5 max-w-xl">
            <span class="material-symbols-outlined text-[18px] text-terracotta shrink-0">science</span>
            <span><strong class="text-espresso">Filter kertas</strong> = rasa asli jernih; <strong class="text-espresso">Press</strong> = body tebal; <strong class="text-espresso">Espresso/Latte</strong> = intens &amp; creamy.</span>
          </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-5">
          <?php foreach ($methods as $m): ?>
            <?php
              $mId = (int) $m['id'];
              $methodImgUrl = resolveMethodImageUrl((string) $m['nama_metode']);
              $methodProfile = getMethodProfile((string) $m['nama_metode']);
              $methodStok = $m['stok_porsi'] !== null ? (int) $m['stok_porsi'] : null;
              $methodHabis = $methodStok !== null && $methodStok <= 0;
              $methodMenipis = $methodStok !== null && $methodStok > 0 && $methodStok <= 3;
            ?>
            <div class="group bg-paper border border-sand rounded-2xl overflow-hidden flex flex-col justify-between hover:border-[#CEC4B4] hover:shadow-ambient hover:-translate-y-0.5 transition-all duration-300">
              <div class="flex-1 flex flex-col">
                <div class="relative aspect-[4/3] w-full bg-[radial-gradient(circle_at_center,#3B281E_0%,#120C09_100%)] overflow-hidden">
                  <img
                    src="<?= e($methodImgUrl) ?>"
                    alt="Teknik seduh <?= e($m['nama_metode']) ?>"
                    class="relative z-10 w-full h-full object-contain group-hover:scale-[1.03] transition-transform duration-300"
                    loading="lazy"
                    decoding="async"
                    onerror="this.style.display='none'"
                  />
                  <div class="absolute inset-x-0 top-0 z-20 h-14 bg-gradient-to-b from-espresso-dark/40 to-transparent pointer-events-none"></div>
                  <div class="absolute top-3 left-3 z-30">
                    <span class="px-2.5 py-1 rounded-full border text-[10px] font-bold uppercase tracking-wider shadow-xs <?= e($methodProfile['badge_class']) ?>">
                      <?= e($methodProfile['dampak_badge']) ?>
                    </span>
                  </div>
                  <div class="absolute top-3 right-3 z-30">
                    <?php if ($methodStok !== null): ?>
                      <span
                        id="method-card-badge-<?= $mId ?>"
                        class="px-2.5 py-1 rounded-full font-mono-tech text-[11px] font-semibold border shadow-xs <?= $methodHabis ? 'bg-[#FFEBEE] text-[#93000A] border-[#F5C6CB]' : ($methodMenipis ? 'bg-terracotta-soft text-[#8F3F27] border-[#F3D1C4]' : 'bg-white/95 text-espresso border-sand') ?>"
                      >
                        <?= $methodHabis ? 'Habis (0)' : 'Sisa ' . $methodStok ?>
                      </span>
                    <?php else: ?>
                      <span class="px-2.5 py-1 rounded-full bg-espresso/95 text-cream font-mono-tech text-[11px] font-semibold shadow-xs">
                        ~<?= (int) $m['estimasi_menit'] ?>m
                      </span>
                    <?php endif; ?>
                  </div>
                </div>

                <div class="p-4 sm:p-5 flex-1 flex flex-col justify-between gap-3">
                  <div class="space-y-2">
                    <div>
                      <span class="font-mono-tech text-[10px] font-semibold uppercase tracking-wider text-outline block"><?= e($methodProfile['kategori']) ?></span>
                      <h3 class="text-xl font-extrabold text-espresso group-hover:text-terracotta transition-colors">
                        <?= e($m['nama_metode']) ?>
                      </h3>
                    </div>

                    <p class="text-xs text-muted leading-relaxed">
                      <strong class="text-espresso">Beda:</strong> <?= e($methodProfile['perbedaan']) ?>
                    </p>
                    <p class="text-xs text-muted bg-surface-low border border-sand rounded-xl p-2.5 leading-relaxed">
                      <strong class="text-terracotta">Ke rasa:</strong> <?= e($methodProfile['pengaruh_rasa']) ?>
                    </p>
                  </div>

                  <div class="flex items-center justify-between gap-2 px-3 py-2 rounded-xl bg-surface-low border border-sand/80 font-mono-tech text-[11px] text-espresso">
                    <span>Dosis <?= (int) $m['rasio_kopi_gram'] ?>g</span>
                    <span class="font-bold <?= (int) $m['biaya_tambahan'] > 0 ? 'text-terracotta' : 'text-sage-text' ?>">
                      <?= (int) $m['biaya_tambahan'] > 0 ? '+' . e(formatRupiah((int) $m['biaya_tambahan'])) : 'Termasuk' ?>
                    </span>
                  </div>
                  <?php if ($methodStok !== null): ?>
                    <div class="flex justify-between text-xs px-1">
                      <span class="text-muted">Batch harian:</span>
                      <strong id="method-card-stock-<?= $mId ?>" class="font-mono-tech <?= $methodHabis ? 'text-[#93000A]' : ($methodMenipis ? 'text-[#8F3F27]' : 'text-sage-text') ?>">
                        <?= $methodHabis ? 'Habis (0 porsi)' : 'Terbatas • ' . $methodStok . ' porsi' ?>
                      </strong>
                    </div>
                  <?php endif; ?>
                </div>
              </div>

              <div class="px-4 sm:px-5 pb-4 sm:pb-5">
                <button
                  type="button"
                  id="btn-use-method-<?= $mId ?>"
                  onclick="openOrderDrawer(null, <?= $mId ?>)"
                  <?= $methodHabis ? 'disabled' : '' ?>
                  class="w-full py-2.5 rounded-full text-xs font-bold transition-colors flex items-center justify-center gap-1.5 <?= $methodHabis ? 'bg-surface-mid text-outline cursor-not-allowed' : 'bg-surface-low border border-sand hover:bg-espresso hover:border-espresso text-espresso hover:text-cream' ?>"
                >
                  <span><?= $methodHabis ? 'Persediaan Habis' : 'Pakai ' . e($m['nama_metode']) ?></span>
                  <span class="material-symbols-outlined text-[15px]">arrow_forward</span>
                </button>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </section>

      <!-- =================================================================== -->
      <!-- SECTION 4: ANTREAN SEDUH LIVE                                       -->
      <!-- =================================================================== -->
      <section id="antrean-section" class="scroll-mt-24 bg-paper border border-sand rounded-3xl p-5 sm:p-8 shadow-xs space-y-6">
        <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 border-b border-sand pb-4">
          <div class="flex items-start gap-3">
            <span class="w-3 h-3 rounded-full bg-terracotta animate-pulse mt-1.5 shrink-0"></span>
            <div>
              <span class="font-mono-tech text-[10px] font-bold uppercase tracking-wider text-outline block">Live Bar Monitor</span>
              <h2 class="text-2xl font-extrabold text-espresso tracking-tight">Antrean Seduh Real-Time</h2>
              <p class="text-xs sm:text-sm text-muted">
                Otomatis sinkron setiap 5 detik — pantau progress racikan kopimu dari meja.
              </p>
            </div>
          </div>
          <div class="flex items-center gap-2.5 flex-wrap">
            <span class="px-3.5 py-1.5 rounded-full bg-surface-low border border-sand font-mono-tech text-xs font-semibold text-espresso" id="live-clock-badge">
              Waktu Bar: <?= date('H:i') ?> WIB
            </span>
            <button type="button" onclick="refreshLiveQueue(true)" class="inline-flex items-center gap-1.5 px-4 py-1.5 rounded-full bg-espresso hover:bg-terracotta text-xs font-bold text-cream transition-colors">
              <span class="material-symbols-outlined text-[15px]">sync</span>
              <span>Segarkan</span>
            </button>
          </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-5" id="live-queue-grid">
          <!-- Kolom 1: Menunggu -->
          <div class="bg-surface-low border border-sand rounded-2xl p-4 space-y-3">
            <div class="flex items-center justify-between">
              <span class="text-xs font-bold uppercase tracking-wider text-espresso flex items-center gap-1.5">
                <span class="material-symbols-outlined text-[17px] text-outline">hourglass_empty</span>
                Menunggu (<span id="count-menunggu"><?= count($groupedQueue['Menunggu']) ?></span>)
              </span>
              <span class="font-mono-tech text-[11px] text-outline">Dalam Antrean</span>
            </div>
            <div class="space-y-2.5" id="col-menunggu">
              <?php if (empty($groupedQueue['Menunggu'])): ?>
                <p class="text-xs text-muted italic py-4 text-center">Belum ada pesanan menunggu.</p>
              <?php else: ?>
                <?php foreach ($groupedQueue['Menunggu'] as $ord): ?>
                  <div class="bg-paper border border-sand rounded-xl p-3 space-y-1">
                    <div class="flex items-center justify-between gap-2">
                      <span class="font-mono-tech text-xs font-bold text-espresso"><?= e($ord['kode_pesanan']) ?> • <?= e(formatJamSingkat((string) $ord['created_at'])) ?></span>
                      <span class="text-[11px] px-2 py-0.5 rounded-full bg-surface-mid text-espresso font-semibold"><?= e($ord['nama_metode']) ?></span>
                    </div>
                    <p class="text-sm font-bold text-espresso"><?= e($ord['nama_kopi']) ?></p>
                    <?php if (!empty($ord['catatan'])): ?>
                      <p class="text-[11px] text-[#8F3F27] font-medium"><?= e($ord['catatan']) ?></p>
                    <?php endif; ?>
                  </div>
                <?php endforeach; ?>
              <?php endif; ?>
            </div>
          </div>

          <!-- Kolom 2: Sedang Diseduh -->
          <div class="bg-surface border-2 border-[#E9BFB1] rounded-2xl p-4 space-y-3 shadow-xs">
            <div class="flex items-center justify-between">
              <span class="text-xs font-bold uppercase tracking-wider text-terracotta flex items-center gap-1.5">
                <span class="w-2 h-2 rounded-full bg-terracotta animate-pulse"></span>
                Sedang Diseduh (<span id="count-seduh"><?= count($groupedQueue['Sedang Diseduh']) ?></span>)
              </span>
              <span class="font-mono-tech text-[11px] font-bold text-terracotta">Pouring Live</span>
            </div>
            <div class="space-y-2.5" id="col-seduh">
              <?php if (empty($groupedQueue['Sedang Diseduh'])): ?>
                <p class="text-xs text-muted italic py-4 text-center">Barista siap menyeduh pesanan berikutnya.</p>
              <?php else: ?>
                <?php foreach ($groupedQueue['Sedang Diseduh'] as $ord): ?>
                  <div class="bg-terracotta-soft/75 border border-[#F3D1C4] rounded-xl p-3 space-y-1">
                    <div class="flex items-center justify-between gap-2">
                      <span class="font-mono-tech text-xs font-bold text-[#8F3F27]"><?= e($ord['kode_pesanan']) ?> • <?= e(formatJamSingkat((string) $ord['created_at'])) ?></span>
                      <span class="text-[11px] px-2.5 py-0.5 rounded-full bg-terracotta text-white font-bold"><?= e($ord['nama_metode']) ?></span>
                    </div>
                    <p class="text-sm font-bold text-espresso"><?= e($ord['nama_kopi']) ?></p>
                    <?php if (!empty($ord['catatan'])): ?>
                      <p class="text-[11px] text-[#8F3F27] font-medium"><?= e($ord['catatan']) ?></p>
                    <?php endif; ?>
                    <p class="text-xs text-[#772F18]">Sedang diracik barista • Est. ~<?= (int) $ord['estimasi_menit'] ?> menit</p>
                  </div>
                <?php endforeach; ?>
              <?php endif; ?>
            </div>
          </div>

          <!-- Kolom 3: Selesai -->
          <div class="bg-surface-low border border-sand rounded-2xl p-4 space-y-3">
            <div class="flex items-center justify-between">
              <span class="text-xs font-bold uppercase tracking-wider text-sage-text flex items-center gap-1.5">
                <span class="material-symbols-outlined text-[17px] text-sage-text">check_circle</span>
                Siap &amp; Selesai (<span id="count-selesai"><?= count($groupedQueue['Selesai']) ?></span>)
              </span>
              <span class="font-mono-tech text-[11px] text-outline">Hari Ini</span>
            </div>
            <div class="space-y-2.5" id="col-selesai">
              <?php if (empty($groupedQueue['Selesai'])): ?>
                <p class="text-xs text-muted italic py-4 text-center">Belum ada pesanan selesai hari ini.</p>
              <?php else: ?>
                <?php foreach ($groupedQueue['Selesai'] as $ord): ?>
                  <div class="bg-sage-soft/75 border border-[#C2D6CD] rounded-xl p-3 space-y-1">
                    <div class="flex items-center justify-between gap-2">
                      <span class="font-mono-tech text-xs font-bold text-espresso"><?= e($ord['kode_pesanan']) ?> • <?= e(formatJamSingkat((string) $ord['created_at'])) ?></span>
                      <span class="text-[11px] px-2.5 py-0.5 rounded-full bg-white text-sage-text border border-[#C2D6CD] font-bold">Siap Disajikan</span>
                    </div>
                    <p class="text-sm font-semibold text-espresso"><?= e($ord['nama_kopi']) ?> • <?= e($ord['nama_metode']) ?></p>
                  </div>
                <?php endforeach; ?>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </section>

      <!-- =================================================================== -->
      <!-- SECTION 5: ETIKET MENIKMATI SEDUHAN                                 -->
      <!-- =================================================================== -->
      <section id="filosofi-section" class="scroll-mt-24 bg-paper border border-sand rounded-3xl p-6 lg:p-10 grid grid-cols-1 lg:grid-cols-12 gap-8 items-center">
        <div class="lg:col-span-4 space-y-2">
          <span class="font-mono-tech text-[11px] uppercase tracking-wider text-terracotta font-bold">Slow Bar Etiquette</span>
          <h3 class="text-2xl sm:text-3xl font-extrabold text-espresso tracking-tight">Meresapi Setiap Lapisan Suhu</h3>
          <p class="font-editorial italic text-lg text-muted">
            Kopi manual brew punya tiga babak rasa saat suhunya turun perlahan di gelasmu.
          </p>
        </div>
        <div class="lg:col-span-8 grid grid-cols-1 md:grid-cols-3 gap-4">
          <div class="p-4 bg-surface-low border border-sand rounded-2xl space-y-1.5">
            <span class="inline-block font-mono-tech text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-paper border border-sand text-espresso">1. Panas • 65–70°C</span>
            <h4 class="text-sm font-bold text-espresso pt-1">Aroma &amp; Kelembutan</h4>
            <p class="text-xs text-muted leading-relaxed">Uap awal membuka aroma floral, karamel, dan rasa manis dasar yang bersih.</p>
          </div>
          <div class="p-4 bg-surface-low border border-sand rounded-2xl space-y-1.5">
            <span class="inline-block font-mono-tech text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-paper border border-sand text-espresso">2. Hangat • 50–60°C</span>
            <h4 class="text-sm font-bold text-espresso pt-1">Karakter Buah Mekar</h4>
            <p class="text-xs text-muted leading-relaxed">Keasaman segar citrus, peach, dan beri muncul paling seimbang dan jernih.</p>
          </div>
          <div class="p-4 bg-surface-low border border-sand rounded-2xl space-y-1.5">
            <span class="inline-block font-mono-tech text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-paper border border-sand text-espresso">3. Sejuk • 35–45°C</span>
            <h4 class="text-sm font-bold text-espresso pt-1">Sweet Aftertaste</h4>
            <p class="text-xs text-muted leading-relaxed">Sesapan terakhir terasa paling manis menyerupai madu &amp; gula aren alami.</p>
          </div>
        </div>
      </section>

    </div>
  </main>

  <!-- Floating Bottom Quick-Order Dock -->
  <div id="floating-order-dock" class="fixed bottom-4 left-1/2 -translate-x-1/2 z-30 w-[calc(100%-2rem)] max-w-md transition-all duration-300">
    <div class="bg-espresso text-cream rounded-full px-4 py-2.5 shadow-float border border-white/10 flex items-center justify-between gap-3">
      <div class="min-w-0 pl-1">
        <span class="block text-xs font-bold text-white truncate">Racik Kopi Nusantara</span>
        <span class="font-mono-tech text-[11px] text-[#DAC2B5] block truncate">Mulai <?= e(formatRupiah($minCupPrice)) ?> • Tanpa Antre Kasir</span>
      </div>
      <button
        type="button"
        onclick="openOrderDrawer()"
        class="shrink-0 px-4 py-2 rounded-full bg-terracotta hover:bg-terracotta-dark text-white text-xs font-bold inline-flex items-center gap-1.5 transition-colors"
      >
        <span>Pesan Cepat</span>
        <span class="material-symbols-outlined text-[15px]">arrow_forward</span>
      </button>
    </div>
  </div>

  <!-- Slide-Over Drawer / Bottom Sheet Pemesanan -->
  <div id="order-drawer" class="fixed inset-0 z-50 hidden pointer-events-none opacity-0 transition-opacity duration-300 items-end sm:items-stretch justify-end" aria-hidden="true">
    <div id="order-drawer-backdrop" onclick="closeOrderDrawer()" class="absolute inset-0 bg-espresso-dark/60 backdrop-blur-sm transition-opacity duration-300 opacity-0"></div>

    <div id="order-drawer-panel" class="relative w-full sm:max-w-xl bg-surface rounded-t-3xl sm:rounded-none max-h-[92vh] sm:max-h-none sm:h-full shadow-2xl transform translate-y-full sm:translate-y-0 sm:translate-x-full transition-transform duration-300 ease-out pointer-events-auto flex flex-col border-t sm:border-t-0 sm:border-l border-sand overflow-hidden">
      <!-- Handle Mobile & Header Tetap -->
      <div class="px-5 sm:px-7 pt-3 sm:pt-6 pb-4 bg-paper border-b border-sand shrink-0">
        <div class="w-10 h-1 rounded-full bg-sand mx-auto mb-3 sm:hidden"></div>
        <div class="flex items-start justify-between gap-3">
          <div>
            <span class="font-mono-tech text-[10px] font-bold uppercase tracking-widest text-terracotta">Instant Order • Slow Bar</span>
            <h2 class="text-xl sm:text-2xl font-extrabold text-espresso tracking-tight" id="drawer-title">Racik Pesanan Kopimu</h2>
            <p class="text-xs text-muted mt-0.5" id="drawer-subtitle">Tap beans, pilih alat seduh, dan lihat suhu idealnya.</p>
          </div>
          <button type="button" onclick="closeOrderDrawer()" class="w-9 h-9 rounded-full bg-surface-low hover:bg-sand flex items-center justify-center text-espresso transition-colors shrink-0">
            <span class="material-symbols-outlined text-[20px]">close</span>
          </button>
        </div>
      </div>

      <!-- Konten Form Scrollable -->
      <form id="brew-order-form" action="/proses-order" method="POST" class="flex-1 flex flex-col min-h-0" onsubmit="submitOrderForm(event)">
        <div class="flex-1 overflow-y-auto px-5 sm:px-7 py-5 space-y-6">
          <div id="order-error-banner" class="hidden px-4 py-3 rounded-xl border bg-[#FFEBEE] border-[#F5C6CB] text-[#93000A] text-xs font-medium"></div>

          <!-- 1. Pilih Beans (Visual Quick-Tap + Dropdown Fallback) -->
          <div class="space-y-2.5">
            <div class="flex items-center justify-between gap-2">
              <label for="order-bean-select" class="block text-xs font-extrabold uppercase tracking-wider text-espresso">
                1. Pilih Beans
              </label>
              <span class="text-[11px] text-outline">Tap kartu atau pilih di daftar</span>
            </div>

            <div id="drawer-beans-visual" class="flex gap-2 overflow-x-auto no-scrollbar pb-1"></div>

            <select
              id="order-bean-select"
              name="biji_kopi_id"
              required
              onchange="updateOrderCalculator()"
              class="w-full h-10 px-3.5 rounded-xl bg-paper border border-sand text-xs sm:text-sm font-medium text-espresso focus:outline-none focus:border-espresso"
            >
              <?php foreach ($beans as $b): ?>
                <?php $optOut = (int) $b['stok_gram'] < $minRatio; ?>
                <option value="<?= (int) $b['id'] ?>" <?= $optOut ? 'disabled' : '' ?>>
                  <?= e($b['nama_kopi']) ?> — Cup <?= e(formatRupiah((int) $b['harga'])) ?> • Beans <?= e(formatRupiah((int) ($b['harga_per_kg'] ?? 250000))) ?>/kg (<?= $optOut ? 'Stok Habis' : 'Sisa ' . (int) $b['stok_gram'] . 'g' ?>)
                </option>
              <?php endforeach; ?>
            </select>

            <div class="flex items-center gap-3 bg-paper border border-sand rounded-xl p-2.5">
              <img id="drawer-bean-thumb" src="" alt="" class="w-12 h-12 rounded-lg object-cover bg-surface-mid shrink-0" />
              <div class="min-w-0 space-y-0.5">
                <p class="text-xs font-semibold text-espresso" id="drawer-bean-meta"></p>
                <p class="text-[11px] text-muted leading-snug" id="drawer-bean-process-note"></p>
              </div>
            </div>
          </div>

          <!-- 2. Pilih Teknik Penyeduhan -->
          <div class="space-y-2.5">
            <span class="block text-xs font-extrabold uppercase tracking-wider text-espresso">
              2. Pilih Teknik Penyeduhan
            </span>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2" id="drawer-methods-grid">
              <?php foreach ($methods as $idx => $m): ?>
                <?php
                  $mId = (int) $m['id'];
                  $drawerMethodImg = resolveMethodImageUrl((string) $m['nama_metode']);
                  $drawerProfile = getMethodProfile((string) $m['nama_metode']);
                  $drawerMethodStok = $m['stok_porsi'] !== null ? (int) $m['stok_porsi'] : null;
                  $drawerMethodHabis = $drawerMethodStok !== null && $drawerMethodStok <= 0;
                ?>
                <label
                  id="drawer-method-label-<?= $mId ?>"
                  class="rounded-xl border border-sand bg-paper p-2.5 transition-all flex items-center gap-2.5 <?= $drawerMethodHabis ? 'opacity-50 cursor-not-allowed' : 'cursor-pointer hover:border-espresso has-[:checked]:bg-espresso has-[:checked]:text-cream has-[:checked]:border-espresso' ?>"
                >
                  <input
                    type="radio"
                    name="metode_seduh_id"
                    value="<?= $mId ?>"
                    class="hidden"
                    <?= $idx === 0 && !$drawerMethodHabis ? 'checked' : '' ?>
                    <?= $drawerMethodHabis ? 'disabled' : '' ?>
                    onchange="updateOrderCalculator()"
                  />
                  <img src="<?= e($drawerMethodImg) ?>" alt="<?= e($m['nama_metode']) ?>" class="w-10 h-10 rounded-lg object-cover shrink-0 bg-surface-mid" />
                  <div class="min-w-0 flex-1">
                    <div class="flex items-center justify-between gap-1">
                      <span class="font-bold text-sm truncate"><?= e($m['nama_metode']) ?></span>
                      <span class="font-mono-tech text-[11px] opacity-80 shrink-0"><?= (int) $m['rasio_kopi_gram'] ?>g</span>
                    </div>
                    <div class="text-[10px] opacity-85 truncate">
                      <?= $drawerMethodStok !== null ? ($drawerMethodHabis ? 'Persediaan Habis' : 'Sisa ' . $drawerMethodStok . ' porsi') : e($drawerProfile['dampak_badge']) ?>
                    </div>
                    <div class="font-mono-tech text-[10px] opacity-75 mt-0.5 flex items-center justify-between">
                      <span>~<?= (int) $m['estimasi_menit'] ?>m</span>
                      <span><?= (int) $m['biaya_tambahan'] > 0 ? '+' . e(formatRupiah((int) $m['biaya_tambahan'])) : 'Termasuk' ?></span>
                    </div>
                  </div>
                </label>
              <?php endforeach; ?>
            </div>

            <div id="drawer-method-insight" class="bg-paper border border-sand rounded-xl p-3 space-y-1 text-xs">
              <div class="flex items-center justify-between gap-2">
                <span class="font-mono-tech font-bold text-espresso uppercase tracking-wider text-[10px]" id="insight-category">-</span>
                <span class="px-2 py-0.5 rounded-full bg-terracotta-soft text-[#8F3F27] text-[10px] font-bold" id="insight-impact-badge">-</span>
              </div>
              <p class="text-muted leading-snug">
                <strong class="text-espresso">Beda alat:</strong> <span id="insight-diff">-</span>
              </p>
              <p class="text-muted leading-snug">
                <strong class="text-terracotta">Pengaruh rasa:</strong> <span id="insight-flavor">-</span>
              </p>
            </div>
          </div>

          <!-- 3. Fokus Karakter Rasa & Suhu Seduh (Khusus Manual Brew) -->
          <div class="space-y-2" id="drawer-flavor-section">
            <span class="block text-xs font-extrabold uppercase tracking-wider text-espresso">
              3. Tonjolkan Karakter Rasa &amp; Suhu Seduh
            </span>
            <div id="drawer-flavor-controls" class="space-y-2">
              <div class="grid grid-cols-1 sm:grid-cols-3 gap-2" id="drawer-flavor-targets"></div>
              <div id="drawer-temp-insight" class="bg-paper border border-sand rounded-xl p-3 flex items-start gap-2.5 text-xs">
                <div class="px-2.5 py-1.5 rounded-lg bg-terracotta-soft text-[#8F3F27] font-mono-tech font-bold text-center shrink-0">
                  <span class="block text-sm leading-none" id="drawer-temp-badge">90°C</span>
                  <span class="block text-[9px] mt-0.5" id="drawer-temp-range">89°C–91°C</span>
                </div>
                <div class="min-w-0 space-y-0.5">
                  <span class="text-[10px] font-bold uppercase tracking-wider text-espresso block" id="drawer-temp-category">-</span>
                  <p class="text-muted leading-snug" id="drawer-temp-desc">-</p>
                </div>
              </div>
            </div>
            <div id="drawer-flavor-disabled-notice" class="hidden bg-surface-low border border-sand rounded-xl p-3 text-xs text-muted leading-relaxed">
              <div class="flex items-start gap-2">
                <span class="material-symbols-outlined text-[17px] text-outline shrink-0 mt-0.5">info</span>
                <span id="drawer-flavor-disabled-text">-</span>
              </div>
            </div>
          </div>
        </div>

        <!-- Sticky Bottom Checkout Footer inside Drawer -->
        <div class="px-5 sm:px-7 py-4 bg-paper border-t border-sand shrink-0 space-y-3">
          <div class="space-y-1 text-xs">
            <div class="flex justify-between text-muted">
              <span>Harga Kopi / Cup</span>
              <span class="font-mono-tech font-semibold text-espresso" id="summary-bean-price">Rp 0</span>
            </div>
            <div class="flex justify-between text-muted text-[11px]">
              <span>Referensi Harga Beans / kg</span>
              <span class="font-mono-tech text-espresso/80" id="summary-bean-kg-price">Rp 0/kg</span>
            </div>
            <div class="flex justify-between text-muted">
              <span>Teknik (<span id="summary-method-name">-</span>)</span>
              <span class="font-mono-tech font-semibold text-espresso" id="summary-method-fee">Rp 0</span>
            </div>
            <div id="summary-flavor-temp-row" class="flex justify-between text-muted">
              <span>Fokus Rasa &amp; Suhu</span>
              <span class="font-mono-tech font-semibold text-terracotta" id="summary-flavor-temp">-</span>
            </div>
            <div class="flex justify-between text-muted">
              <span>Takaran / Sisa Stok</span>
              <span class="font-mono-tech font-semibold" id="summary-gram-check">-</span>
            </div>
            <div id="summary-method-stock-row" class="hidden flex justify-between text-muted">
              <span>Persediaan Batch (<span id="summary-method-stock-name">-</span>)</span>
              <span class="font-mono-tech font-semibold" id="summary-method-stock-val">-</span>
            </div>
          </div>

          <div class="flex items-center justify-between gap-4 pt-2 border-t border-sand">
            <div>
              <span class="text-[10px] uppercase tracking-wider text-outline font-bold block">Total Bayar</span>
              <span class="font-mono-tech text-xl font-extrabold text-terracotta" id="summary-total-price">Rp 0</span>
            </div>
            <button
              type="submit"
              id="btn-submit-order"
              class="flex-1 max-w-xs h-12 rounded-full bg-espresso hover:bg-terracotta text-cream font-bold text-sm tracking-wide transition-colors flex items-center justify-center gap-2 shadow-sm disabled:opacity-50 disabled:cursor-not-allowed"
            >
              <span class="material-symbols-outlined text-[18px]">local_cafe</span>
              <span id="btn-submit-label">Seduh Sekarang</span>
            </button>
          </div>
        </div>
      </form>
    </div>
  </div>

  <!-- Toast Notifikasi dengan Aksi Pantau Antrean -->
  <div id="order-toast" class="fixed bottom-5 right-5 z-50 w-[calc(100%-2.5rem)] max-w-sm bg-espresso text-cream px-5 py-4 rounded-2xl shadow-float border border-white/15 flex items-start gap-3 transform translate-y-24 opacity-0 pointer-events-none transition-all duration-300">
    <div class="w-8 h-8 rounded-full bg-terracotta text-white flex items-center justify-center shrink-0 mt-0.5">
      <span class="material-symbols-outlined text-[18px]">check</span>
    </div>
    <div class="min-w-0 flex-1 space-y-1.5">
      <div>
        <h4 class="text-sm font-bold text-white" id="toast-title">Pesanan Diterima</h4>
        <p class="text-xs text-[#DAC2B5] mt-0.5 leading-snug" id="toast-body"></p>
      </div>
      <a href="#antrean-section" onclick="hideOrderToast()" class="inline-flex items-center gap-1 text-[11px] font-bold text-terracotta hover:text-white transition-colors">
        <span>Pantau di Antrean Live</span>
        <span class="material-symbols-outlined text-[14px]">arrow_forward</span>
      </a>
    </div>
  </div>

  <footer class="w-full bg-surface-low border-t border-sand mt-12">
    <div class="max-w-7xl mx-auto px-5 lg:px-10 py-10 flex flex-col md:flex-row items-start md:items-center justify-between gap-6">
      <div>
        <h3 class="text-xl font-extrabold text-espresso tracking-tight">Kala Seduh Slow Bar</h3>
        <p class="font-editorial italic text-base text-muted">Menghargai waktu, suhu air, dan setiap tetes ekstraksi manual.</p>
      </div>
      <div class="text-xs text-muted space-y-1 md:text-right">
        <p class="font-semibold text-espresso">Buka Setiap Hari: 18.00 – 21.00 WIB (Last Order)</p>
        <p>Khusus Sabtu: 18.00 – 23.55 WIB (Last Order)</p>
        <p class="pt-0.5 text-outline">© <?= date('Y') ?> Kala Seduh Slow Bar</p>
      </div>
    </div>
  </footer>

  <script>
    const BEANS_DATA = <?= $beansJson ?: '[]' ?>;
    const METHODS_DATA = <?= $methodsJson ?: '[]' ?>;
    const PROCESS_PROFILES = <?= json_encode(getAllProcessProfiles(), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
    const MIN_RATIO = <?= (int) $minRatio ?>;
    let activeProsesFilter = 'all';
    let activeMoodFilter = 'all';
    let drawerCloseTimer = null;
    let toastTimer = null;
    let renderedFlavorBeanId = 0;
    let selectedFlavorTarget = '';
    let isQueuePolling = false;
    let lastQueueSig = '';
    let lastStocksSig = '';
    let lastMethodStocksSig = '';

    function formatRupiah(num) {
      return 'Rp ' + Number(num || 0).toLocaleString('id-ID');
    }

    function escapeHtml(str) {
      return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
    }

    function toggleProcessGuidePanel(forceShow) {
      const panel = document.getElementById('proses-guide-panel');
      const icon = document.getElementById('icon-toggle-process-guide');
      if (!panel) return;
      const shouldShow = typeof forceShow === 'boolean' ? forceShow : panel.classList.contains('hidden');
      panel.classList.toggle('hidden', !shouldShow);
      if (icon) {
        icon.textContent = shouldShow ? 'expand_less' : 'expand_more';
      }
    }

    function setMoodFilter(mood) {
      activeMoodFilter = mood;
      document.querySelectorAll('.mood-tab').forEach((btn) => {
        const isActive = btn.dataset.mood === mood;
        if (isActive) {
          btn.className = 'mood-tab px-3 py-1.5 rounded-full bg-terracotta text-white text-xs font-bold transition-colors whitespace-nowrap';
        } else {
          btn.className = 'mood-tab px-3 py-1.5 rounded-full bg-surface-low border border-sand hover:bg-surface-mid text-espresso text-xs font-semibold transition-colors whitespace-nowrap';
        }
      });
      applyCatalogFilters();
    }

    function setProcessFilter(proses) {
      activeProsesFilter = proses;
      document.querySelectorAll('.filter-tab').forEach((btn) => {
        const isActive = btn.dataset.proses === proses;
        if (isActive) {
          btn.className = 'filter-tab px-3 py-1 rounded-full bg-espresso text-cream text-xs font-semibold transition-colors whitespace-nowrap';
        } else {
          btn.className = 'filter-tab px-3 py-1 rounded-full bg-surface-low border border-sand hover:bg-surface-mid text-espresso text-xs font-semibold transition-colors whitespace-nowrap';
        }
      });

      const guideTitle = document.getElementById('proses-guide-title');
      const guideSub = document.getElementById('proses-guide-subtitle');
      if (guideTitle && guideSub) {
        if (proses === 'all' || !PROCESS_PROFILES[proses]) {
          guideTitle.textContent = 'Natural, Washed, Honey & Anaerobic';
          guideSub.textContent = 'Metode pasca-panen memengaruhi tingkat manis, keasaman, dan ketebalan rasa beans.';
        } else {
          guideTitle.textContent = PROCESS_PROFILES[proses].judul;
          guideSub.textContent = PROCESS_PROFILES[proses].cocok_untuk;
          toggleProcessGuidePanel(true);
        }
      }

      document.querySelectorAll('.proses-guide-card').forEach((card) => {
        const isMatched = proses === 'all' || card.dataset.guideProses === proses;
        card.classList.toggle('border-terracotta', proses !== 'all' && card.dataset.guideProses === proses);
        card.classList.toggle('bg-terracotta-soft/50', proses !== 'all' && card.dataset.guideProses === proses);
        card.classList.toggle('opacity-55', !isMatched);
      });

      applyCatalogFilters();
    }

    function applyCatalogFilters() {
      const q = (document.getElementById('bean-search-input')?.value || '').trim().toLowerCase();
      const cards = document.querySelectorAll('.bean-card');
      let visibleCount = 0;

      cards.forEach((card) => {
        const matchProses = activeProsesFilter === 'all' || card.dataset.proses === activeProsesFilter;
        const moods = (card.dataset.moods || '').split(',');
        const matchMood = activeMoodFilter === 'all' || moods.includes(activeMoodFilter);
        const matchSearch = q === '' || (card.dataset.search || '').includes(q);

        if (matchProses && matchMood && matchSearch) {
          card.style.display = 'flex';
          visibleCount++;
        } else {
          card.style.display = 'none';
        }
      });

      const countLabel = document.getElementById('catalog-count-label');
      if (countLabel) {
        countLabel.textContent = `Menampilkan ${visibleCount} dari ${cards.length} varian`;
      }

      const emptyMsg = document.getElementById('empty-filter-msg');
      if (emptyMsg) {
        emptyMsg.classList.toggle('hidden', visibleCount > 0);
      }
    }

    function selectBeanInDrawer(beanId) {
      const select = document.getElementById('order-bean-select');
      if (!select) return;
      select.value = String(beanId);
      renderedFlavorBeanId = 0;
      updateOrderCalculator();
    }

    function syncDrawerVisualBeans(activeBeanId) {
      const wrap = document.getElementById('drawer-beans-visual');
      if (!wrap) return;
      wrap.innerHTML = BEANS_DATA.map((b) => {
        const isOut = b.stok_gram < MIN_RATIO;
        const isActive = b.id === activeBeanId;
        return `
          <button
            type="button"
            ${isOut ? 'disabled' : ''}
            onclick="selectBeanInDrawer(${b.id})"
            class="shrink-0 w-36 rounded-xl border p-2 text-left transition-all flex items-center gap-2 ${
              isOut
                ? 'opacity-45 cursor-not-allowed bg-surface-mid border-sand'
                : isActive
                ? 'bg-espresso text-cream border-espresso shadow-xs'
                : 'bg-paper text-espresso border-sand hover:border-espresso'
            }"
          >
            <img src="${escapeHtml(b.gambar_url)}" alt="" class="w-9 h-9 rounded-lg object-cover bg-surface-mid shrink-0" />
            <div class="min-w-0 flex-1">
              <span class="block text-[11px] font-bold leading-tight truncate">${escapeHtml(b.nama_kopi)}</span>
              <span class="font-mono-tech block text-[10px] mt-0.5 ${isActive ? 'text-[#DAC2B5]' : 'text-terracotta font-semibold'}">
                ${isOut ? 'Habis' : formatRupiah(b.harga)}
              </span>
            </div>
          </button>
        `;
      }).join('');
    }

    function openOrderDrawer(beanId, methodId, flavorName) {
      selectedFlavorTarget = flavorName ? String(flavorName) : '';
      renderedFlavorBeanId = 0;
      const select = document.getElementById('order-bean-select');
      const targetMethodObj = methodId ? METHODS_DATA.find((m) => m.id === Number(methodId)) : null;

      if (select) {
        if (beanId) {
          select.value = String(beanId);
        } else {
          const reqGram = targetMethodObj ? Number(targetMethodObj.rasio_kopi_gram || MIN_RATIO) : MIN_RATIO;
          const compatibleBean = BEANS_DATA.find((b) => b.stok_gram >= reqGram)
            || BEANS_DATA.find((b) => b.stok_gram >= MIN_RATIO);
          if (compatibleBean) {
            select.value = String(compatibleBean.id);
          }
        }
      }

      const selectedBeanObj = BEANS_DATA.find((b) => b.id === Number(select?.value || 0));
      if (methodId) {
        const methodRadio = document.querySelector(`input[name="metode_seduh_id"][value="${methodId}"]`);
        if (methodRadio && !methodRadio.disabled) {
          methodRadio.checked = true;
        }
      } else {
        const checkedNow = document.querySelector('input[name="metode_seduh_id"]:checked');
        const checkedMethodObj = checkedNow ? METHODS_DATA.find((m) => m.id === Number(checkedNow.value)) : null;
        const needsBetterMethod = !checkedNow
          || checkedNow.disabled
          || (flavorName && checkedMethodObj && !checkedMethodObj.supports_flavor_tuning)
          || (selectedBeanObj && checkedMethodObj && selectedBeanObj.stok_gram < checkedMethodObj.rasio_kopi_gram);

        if (needsBetterMethod) {
          const radios = Array.from(document.querySelectorAll('input[name="metode_seduh_id"]'));
          const compatibleRadio = radios.find((el) => {
            if (el.disabled) return false;
            const mObj = METHODS_DATA.find((m) => m.id === Number(el.value));
            if (!mObj) return false;
            if (flavorName && !mObj.supports_flavor_tuning) return false;
            return !selectedBeanObj || selectedBeanObj.stok_gram >= mObj.rasio_kopi_gram;
          }) || radios.find((el) => {
            if (el.disabled) return false;
            if (!selectedBeanObj) return true;
            const mObj = METHODS_DATA.find((m) => m.id === Number(el.value));
            return mObj && selectedBeanObj.stok_gram >= mObj.rasio_kopi_gram;
          }) || radios.find((el) => !el.disabled);
          if (compatibleRadio) compatibleRadio.checked = true;
        }
      }
      const errBanner = document.getElementById('order-error-banner');
      if (errBanner) {
        errBanner.classList.add('hidden');
        errBanner.textContent = '';
      }

      updateOrderCalculator();

      if (drawerCloseTimer) {
        clearTimeout(drawerCloseTimer);
        drawerCloseTimer = null;
      }

      const drawer = document.getElementById('order-drawer');
      const backdrop = document.getElementById('order-drawer-backdrop');
      const panel = document.getElementById('order-drawer-panel');
      const dock = document.getElementById('floating-order-dock');
      if (dock) {
        dock.classList.add('opacity-0', 'pointer-events-none', 'translate-y-8');
      }

      drawer.setAttribute('aria-hidden', 'false');
      drawer.classList.remove('hidden', 'pointer-events-none', 'opacity-0');
      drawer.classList.add('flex');
      void drawer.offsetWidth;
      drawer.classList.add('opacity-100');
      if (backdrop) {
        backdrop.classList.remove('opacity-0');
        backdrop.classList.add('opacity-100');
      }
      panel.classList.remove('translate-y-full', 'sm:translate-x-full');
      panel.classList.add('translate-y-0', 'sm:translate-x-0');
    }

    function closeOrderDrawer() {
      const drawer = document.getElementById('order-drawer');
      const backdrop = document.getElementById('order-drawer-backdrop');
      const panel = document.getElementById('order-drawer-panel');
      const dock = document.getElementById('floating-order-dock');
      if (!drawer || !panel) return;
      drawer.setAttribute('aria-hidden', 'true');
      drawer.classList.remove('opacity-100');
      drawer.classList.add('opacity-0', 'pointer-events-none');
      if (backdrop) {
        backdrop.classList.remove('opacity-100');
        backdrop.classList.add('opacity-0');
      }
      panel.classList.remove('translate-y-0', 'sm:translate-x-0');
      panel.classList.add('translate-y-full', 'sm:translate-x-full');
      if (dock) {
        dock.classList.remove('opacity-0', 'pointer-events-none', 'translate-y-8');
      }
      if (drawerCloseTimer) {
        clearTimeout(drawerCloseTimer);
      }
      drawerCloseTimer = setTimeout(() => {
        drawer.classList.remove('flex');
        drawer.classList.add('hidden');
        drawerCloseTimer = null;
      }, 310);
    }

    function selectFlavorTarget(flavorName) {
      selectedFlavorTarget = String(flavorName || '');
      renderedFlavorBeanId = 0;
      updateOrderCalculator();
    }

    function syncFlavorTargetsUI(bean, method) {
      const controlsWrap = document.getElementById('drawer-flavor-controls');
      const disabledNotice = document.getElementById('drawer-flavor-disabled-notice');
      const disabledText = document.getElementById('drawer-flavor-disabled-text');
      const sumFlavorRow = document.getElementById('summary-flavor-temp-row');
      const container = document.getElementById('drawer-flavor-targets');
      const badge = document.getElementById('drawer-temp-badge');
      const range = document.getElementById('drawer-temp-range');
      const cat = document.getElementById('drawer-temp-category');
      const desc = document.getElementById('drawer-temp-desc');
      const sumFlavor = document.getElementById('summary-flavor-temp');

      const supportsTuning = Boolean(method?.supports_flavor_tuning);
      if (controlsWrap) controlsWrap.classList.toggle('hidden', !supportsTuning);
      if (disabledNotice) disabledNotice.classList.toggle('hidden', supportsTuning);
      if (sumFlavorRow) sumFlavorRow.classList.toggle('hidden', !supportsTuning);

      if (!supportsTuning) {
        if (disabledText) {
          disabledText.textContent = method?.tuning_notice
            || `Pemilihan fokus rasa & suhu seduh hanya berlaku untuk seduhan manual (V60, Kalita Wave, AeroPress, Syphon, French Press), tidak berlaku untuk ${method?.nama_metode || 'metode ini'}.`;
        }
        return;
      }

      const targets = Array.isArray(bean?.flavor_targets) && bean.flavor_targets.length > 0
        ? bean.flavor_targets
        : [{ rasa: 'Seimbang', kategori: 'Karakter Seimbang', suhu: 90, rentang: '89°C–91°C', penjelasan: 'Suhu 90°C menghasilkan keseimbangan rasa alami.' }];

      let active = targets.find((t) => t.rasa === selectedFlavorTarget);
      if (!active) {
        active = targets[0];
        selectedFlavorTarget = active.rasa;
      }

      if (container && renderedFlavorBeanId !== bean.id) {
        renderedFlavorBeanId = bean.id;
        container.innerHTML = targets.map((t) => {
          const isActive = t.rasa === active.rasa;
          return `
            <button
              type="button"
              onclick='selectFlavorTarget(${JSON.stringify(t.rasa)})'
              class="rounded-xl border p-2.5 text-left transition-all ${
                isActive
                  ? 'bg-espresso text-cream border-espresso shadow-xs'
                  : 'bg-paper text-espresso border-sand hover:border-espresso'
              }"
            >
              <span class="block text-xs font-bold leading-snug truncate">${escapeHtml(t.rasa)}</span>
              <span class="font-mono-tech block text-[11px] mt-0.5 ${isActive ? 'text-[#DAC2B5]' : 'text-terracotta font-semibold'}">
                Suhu ${Number(t.suhu)}°C
              </span>
            </button>
          `;
        }).join('');
      }

      if (badge) badge.textContent = `${Number(active.suhu)}°C`;
      if (range) range.textContent = active.rentang || '';
      if (cat) cat.textContent = `${active.rasa} • ${active.kategori}`;
      if (desc) desc.textContent = active.penjelasan || '';
      if (sumFlavor) sumFlavor.textContent = `${active.rasa} • ${Number(active.suhu)}°C`;
    }

    function updateOrderCalculator() {
      const beanId = Number(document.getElementById('order-bean-select')?.value || 0);
      const checkedMethod = document.querySelector('input[name="metode_seduh_id"]:checked');
      const methodId = Number(checkedMethod ? checkedMethod.value : 0);

      const bean = BEANS_DATA.find((b) => b.id === beanId);
      const method = METHODS_DATA.find((m) => m.id === methodId);

      const beanMeta = document.getElementById('drawer-bean-meta');
      const beanProcessNote = document.getElementById('drawer-bean-process-note');
      const beanThumb = document.getElementById('drawer-bean-thumb');
      const sumBean = document.getElementById('summary-bean-price');
      const sumBeanKg = document.getElementById('summary-bean-kg-price');
      const sumMethodName = document.getElementById('summary-method-name');
      const sumMethodFee = document.getElementById('summary-method-fee');
      const sumGramCheck = document.getElementById('summary-gram-check');
      const sumTotal = document.getElementById('summary-total-price');
      const submitBtn = document.getElementById('btn-submit-order');
      const submitLabel = document.getElementById('btn-submit-label');

      if (!bean || !method) {
        if (submitBtn) submitBtn.disabled = true;
        return;
      }

      syncDrawerVisualBeans(bean.id);
      syncFlavorTargetsUI(bean, method);

      if (beanThumb && bean.gambar_url) {
        beanThumb.src = bean.gambar_url;
        beanThumb.alt = bean.nama_kopi;
      }
      if (beanMeta) {
        beanMeta.textContent = `${bean.origin} • ${bean.proses} • Beans ${formatRupiah(bean.harga_per_kg)}/kg`;
      }
      if (beanProcessNote) {
        const pInfo = PROCESS_PROFILES[bean.proses];
        beanProcessNote.textContent = pInfo
          ? `${pInfo.judul}: ${pInfo.cara_proses}`
          : '';
      }

      const insightCat = document.getElementById('insight-category');
      const insightBadge = document.getElementById('insight-impact-badge');
      const insightDiff = document.getElementById('insight-diff');
      const insightFlavor = document.getElementById('insight-flavor');
      if (insightCat) insightCat.textContent = method.kategori || 'Teknik Penyeduhan';
      if (insightBadge) insightBadge.textContent = method.dampak_badge || '';
      if (insightDiff) insightDiff.textContent = method.perbedaan || '';
      if (insightFlavor) insightFlavor.textContent = method.pengaruh_rasa || '';

      const beansCukup = bean.stok_gram >= method.rasio_kopi_gram;
      const metodeCukup = method.stok_porsi === null || method.stok_porsi > 0;
      const bisaSeduh = beansCukup && metodeCukup;
      const total = bean.harga + method.biaya_tambahan;

      if (sumBean) sumBean.textContent = formatRupiah(bean.harga);
      if (sumBeanKg) sumBeanKg.textContent = `${formatRupiah(bean.harga_per_kg)}/kg`;
      if (sumMethodName) sumMethodName.textContent = method.nama_metode;
      if (sumMethodFee) sumMethodFee.textContent = formatRupiah(method.biaya_tambahan);
      if (sumTotal) sumTotal.textContent = formatRupiah(total);

      if (sumGramCheck) {
        sumGramCheck.textContent = `Butuh ${method.rasio_kopi_gram}g / Sisa ${bean.stok_gram}g`;
        sumGramCheck.className = beansCukup
          ? 'font-mono-tech font-semibold text-sage-text'
          : 'font-mono-tech font-semibold text-[#93000A]';
      }

      const methodStockRow = document.getElementById('summary-method-stock-row');
      const methodStockName = document.getElementById('summary-method-stock-name');
      const methodStockVal = document.getElementById('summary-method-stock-val');
      if (methodStockRow && methodStockName && methodStockVal) {
        if (method.stok_porsi !== null) {
          methodStockRow.classList.remove('hidden');
          methodStockName.textContent = method.nama_metode;
          methodStockVal.textContent = method.stok_porsi > 0 ? `Sisa ${method.stok_porsi} porsi` : 'Habis (0 porsi)';
          methodStockVal.className = method.stok_porsi > 0
            ? 'font-mono-tech font-semibold text-sage-text'
            : 'font-mono-tech font-semibold text-[#93000A]';
        } else {
          methodStockRow.classList.add('hidden');
        }
      }

      if (submitBtn && submitLabel) {
        submitBtn.disabled = !bisaSeduh;
        if (!metodeCukup) {
          submitLabel.textContent = `Persediaan ${method.nama_metode} Habis`;
        } else if (!beansCukup) {
          submitLabel.textContent = `Stok ${bean.nama_kopi} Kurang`;
        } else {
          submitLabel.textContent = 'Seduh Sekarang';
        }
      }
    }

    function updateMethodStockUI(methodId, newMethodStock) {
      const method = METHODS_DATA.find((m) => m.id === Number(methodId));
      if (!method) return;
      method.stok_porsi = newMethodStock === null || newMethodStock === undefined ? null : Number(newMethodStock);

      const isLimited = method.stok_porsi !== null;
      if (!isLimited) return;

      const habis = method.stok_porsi <= 0;
      const menipis = !habis && method.stok_porsi <= 3;

      const cardBadge = document.getElementById(`method-card-badge-${methodId}`);
      if (cardBadge) {
        cardBadge.className = 'px-2.5 py-1 rounded-full font-mono-tech text-[11px] font-semibold border shadow-xs ' + (
          habis
            ? 'bg-[#FFEBEE] text-[#93000A] border-[#F5C6CB]'
            : menipis
            ? 'bg-terracotta-soft text-[#8F3F27] border-[#F3D1C4]'
            : 'bg-white/95 text-espresso border-sand'
        );
        cardBadge.textContent = habis ? 'Habis (0)' : `Sisa ${method.stok_porsi}`;
      }

      const cardStock = document.getElementById(`method-card-stock-${methodId}`);
      if (cardStock) {
        cardStock.className = 'font-mono-tech ' + (habis ? 'text-[#93000A]' : (menipis ? 'text-[#8F3F27]' : 'text-sage-text'));
        cardStock.textContent = habis ? 'Habis (0 porsi)' : `Terbatas • ${method.stok_porsi} porsi`;
      }

      const cardBtn = document.getElementById(`btn-use-method-${methodId}`);
      if (cardBtn) {
        cardBtn.disabled = habis;
        cardBtn.className = 'w-full py-2.5 rounded-full text-xs font-bold transition-colors flex items-center justify-center gap-1.5 ' + (
          habis
            ? 'bg-surface-mid text-outline cursor-not-allowed'
            : 'bg-surface-low border border-sand hover:bg-espresso hover:border-espresso text-espresso hover:text-cream'
        );
        cardBtn.innerHTML = `<span>${habis ? 'Persediaan Habis' : 'Pakai ' + escapeHtml(method.nama_metode)}</span><span class="material-symbols-outlined text-[15px]">arrow_forward</span>`;
      }

      const label = document.getElementById(`drawer-method-label-${methodId}`);
      const radio = document.querySelector(`input[name="metode_seduh_id"][value="${methodId}"]`);
      if (label && radio) {
        radio.disabled = habis;
        label.className = 'rounded-xl border border-sand bg-paper p-2.5 transition-all flex items-center gap-2.5 ' + (
          habis
            ? 'opacity-50 cursor-not-allowed'
            : 'cursor-pointer hover:border-espresso has-[:checked]:bg-espresso has-[:checked]:text-cream has-[:checked]:border-espresso'
        );
        const subText = label.querySelector('.min-w-0 > div:nth-child(2)');
        if (subText) {
          subText.textContent = habis ? 'Persediaan Habis' : `Sisa ${method.stok_porsi} porsi`;
        }
      }
    }

    function updateBeanCardStockUI(beanId, newStock) {
      const bean = BEANS_DATA.find((b) => b.id === Number(beanId));
      if (bean) {
        bean.stok_gram = Number(newStock);
      }

      const badge = document.getElementById(`stock-badge-${beanId}`);
      const cupEst = document.getElementById(`cup-est-${beanId}`);
      const btn = document.getElementById(`btn-order-bean-${beanId}`);
      const option = document.querySelector(`#order-bean-select option[value="${beanId}"]`);

      const isOut = newStock < MIN_RATIO;
      const isLow = !isOut && newStock < 100;

      if (badge) {
        badge.className = 'px-2.5 py-1 rounded-full font-mono-tech text-[11px] font-semibold border shadow-xs ' + (
          isOut
            ? 'bg-[#FFEBEE] text-[#93000A] border-[#F5C6CB]'
            : isLow
            ? 'bg-terracotta-soft text-[#8F3F27] border-[#F3D1C4]'
            : 'bg-white/95 text-espresso border-sand'
        );
        badge.textContent = isOut
          ? 'Habis (0g)'
          : isLow
          ? `Menipis • ${newStock}g`
          : `${Number(newStock).toLocaleString('id-ID')}g`;
      }

      if (cupEst) {
        cupEst.textContent = `≈ ${Math.floor(newStock / Math.max(1, MIN_RATIO))} cangkir`;
      }

      if (btn) {
        btn.disabled = isOut;
        btn.className = 'px-5 py-2.5 rounded-full text-xs font-bold tracking-wide transition-colors inline-flex items-center gap-1.5 whitespace-nowrap ' + (
          isOut
            ? 'bg-surface-mid text-outline cursor-not-allowed'
            : 'bg-espresso hover:bg-terracotta text-cream shadow-xs'
        );
        btn.innerHTML = `<span>${isOut ? 'Habis' : 'Pilih'}</span><span class="material-symbols-outlined text-[15px]">arrow_forward</span>`;
      }

      if (option && bean) {
        option.disabled = isOut;
        option.textContent = `${bean.nama_kopi} — Cup ${formatRupiah(bean.harga)} • Beans ${formatRupiah(bean.harga_per_kg)}/kg (${isOut ? 'Stok Habis' : 'Sisa ' + newStock + 'g'})`;
      }

      document.querySelectorAll(`.bean-flavor-btn-${beanId}`).forEach((fBtn) => {
        fBtn.disabled = isOut;
        fBtn.classList.toggle('opacity-50', isOut);
        fBtn.classList.toggle('cursor-not-allowed', isOut);
      });

      const heroStockEl = document.getElementById('hero-featured-stock');
      if (heroStockEl && Number(heroStockEl.dataset.featuredId) === Number(beanId)) {
        heroStockEl.textContent = isOut
          ? 'Stok Habis'
          : `Tersedia • ${Number(newStock).toLocaleString('id-ID')}g`;
      }
    }

    function hideOrderToast() {
      const toast = document.getElementById('order-toast');
      if (!toast) return;
      if (toastTimer) {
        clearTimeout(toastTimer);
        toastTimer = null;
      }
      toast.classList.add('translate-y-24', 'opacity-0', 'pointer-events-none');
      toast.classList.remove('translate-y-0', 'opacity-100');
    }

    function showToast(title, body) {
      const toast = document.getElementById('order-toast');
      const titleEl = document.getElementById('toast-title');
      const bodyEl = document.getElementById('toast-body');
      if (!toast || !titleEl || !bodyEl) return;

      if (toastTimer) {
        clearTimeout(toastTimer);
      }

      titleEl.textContent = title;
      bodyEl.textContent = body;
      toast.classList.remove('translate-y-24', 'opacity-0', 'pointer-events-none');
      toast.classList.add('translate-y-0', 'opacity-100');

      toastTimer = setTimeout(() => {
        hideOrderToast();
      }, 6000);
    }

    async function submitOrderForm(event) {
      event.preventDefault();
      const form = event.target;
      const errBanner = document.getElementById('order-error-banner');
      const submitBtn = document.getElementById('btn-submit-order');
      const submitLabel = document.getElementById('btn-submit-label');

      if (errBanner) errBanner.classList.add('hidden');
      if (submitBtn) submitBtn.disabled = true;
      if (submitLabel) submitLabel.textContent = 'Mengirim ke Bar...';

      const selectedMethodId = Number(form.querySelector('input[name="metode_seduh_id"]:checked')?.value || 0);
      const selectedMethodObj = METHODS_DATA.find((m) => m.id === selectedMethodId);
      const payload = {
        biji_kopi_id: Number(form.biji_kopi_id.value),
        metode_seduh_id: selectedMethodId,
        fokus_rasa: selectedMethodObj?.supports_flavor_tuning ? (selectedFlavorTarget || '') : '',
      };

      try {
        const res = await fetch('/proses-order', {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
          },
          body: JSON.stringify(payload),
        });
        const data = await res.json();

        if (!res.ok || !data.success) {
          throw new Error(data.message || 'Gagal mengirim pesanan.');
        }

        updateBeanCardStockUI(data.biji_kopi_id, data.updated_stok_gram);
        if (data.metode_seduh_id && data.updated_method_stok !== undefined) {
          updateMethodStockUI(data.metode_seduh_id, data.updated_method_stok);
        }
        closeOrderDrawer();

        const nextBean = BEANS_DATA.find((b) => b.stok_gram >= MIN_RATIO);
        const selectEl = document.getElementById('order-bean-select');
        if (selectEl && nextBean) {
          selectEl.value = String(nextBean.id);
        }
        const firstMethod = Array.from(form.querySelectorAll('input[name="metode_seduh_id"]')).find((el) => !el.disabled);
        if (firstMethod) firstMethod.checked = true;

        const flavorNote = data.order.fokus_rasa && data.order.suhu_seduh
          ? ` • Fokus ${data.order.fokus_rasa} (${data.order.suhu_seduh})`
          : '';
        const batchNote = data.updated_method_stok !== null && data.updated_method_stok !== undefined
          ? ` • Sisa ${data.order.nama_metode} ${data.updated_method_stok} porsi`
          : '';
        showToast(
          `Pesanan ${data.order.kode_pesanan} Masuk Bar (${formatRupiah(data.order.total_harga)})`,
          `${data.order.nama_kopi} • ${data.order.nama_metode}${flavorNote}${batchNote}`
        );
        await refreshLiveQueue(false);
      } catch (err) {
        if (errBanner) {
          errBanner.textContent = err.message;
          errBanner.classList.remove('hidden');
        }
      } finally {
        updateOrderCalculator();
      }
    }

    function renderLiveQueue(orders) {
      const waiting = orders.filter((o) => o.status === 'Menunggu');
      const brewing = orders.filter((o) => o.status === 'Sedang Diseduh');
      const done = orders.filter((o) => o.status === 'Selesai');
      const activeTotal = waiting.length + brewing.length;

      const setText = (id, val) => {
        const el = document.getElementById(id);
        if (el) el.textContent = String(val);
      };
      setText('count-menunggu', waiting.length);
      setText('count-seduh', brewing.length);
      setText('count-selesai', done.length);
      setText('hero-active-count', activeTotal);
      setText('nav-active-count', activeTotal);
      setText('mobile-active-count', activeTotal);

      const colMenunggu = document.getElementById('col-menunggu');
      if (colMenunggu) {
        colMenunggu.innerHTML = waiting.length === 0
          ? '<p class="text-xs text-muted italic py-4 text-center">Belum ada pesanan menunggu.</p>'
          : waiting.map((o) => `
            <div class="bg-paper border border-sand rounded-xl p-3 space-y-1">
              <div class="flex items-center justify-between gap-2">
                <span class="font-mono-tech text-xs font-bold text-espresso">${escapeHtml(o.kode_pesanan)} • ${escapeHtml(o.jam_wib)}</span>
                <span class="text-[11px] px-2 py-0.5 rounded-full bg-surface-mid text-espresso font-semibold">${escapeHtml(o.nama_metode)}</span>
              </div>
              <p class="text-sm font-bold text-espresso">${escapeHtml(o.nama_kopi)}</p>
              ${o.catatan ? `<p class="text-[11px] text-[#8F3F27] font-medium">${escapeHtml(o.catatan)}</p>` : ''}
            </div>
          `).join('');
      }

      const colSeduh = document.getElementById('col-seduh');
      if (colSeduh) {
        colSeduh.innerHTML = brewing.length === 0
          ? '<p class="text-xs text-muted italic py-4 text-center">Barista siap menyeduh pesanan berikutnya.</p>'
          : brewing.map((o) => `
            <div class="bg-terracotta-soft/75 border border-[#F3D1C4] rounded-xl p-3 space-y-1">
              <div class="flex items-center justify-between gap-2">
                <span class="font-mono-tech text-xs font-bold text-[#8F3F27]">${escapeHtml(o.kode_pesanan)} • ${escapeHtml(o.jam_wib)}</span>
                <span class="text-[11px] px-2.5 py-0.5 rounded-full bg-terracotta text-white font-bold">${escapeHtml(o.nama_metode)}</span>
              </div>
              <p class="text-sm font-bold text-espresso">${escapeHtml(o.nama_kopi)}</p>
              ${o.catatan ? `<p class="text-[11px] text-[#8F3F27] font-medium">${escapeHtml(o.catatan)}</p>` : ''}
              <p class="text-xs text-[#772F18]">Sedang diracik barista • Est. ~${Number(o.estimasi_menit)} menit</p>
            </div>
          `).join('');
      }

      const colSelesai = document.getElementById('col-selesai');
      if (colSelesai) {
        colSelesai.innerHTML = done.length === 0
          ? '<p class="text-xs text-muted italic py-4 text-center">Belum ada pesanan selesai hari ini.</p>'
          : done.map((o) => `
            <div class="bg-sage-soft/75 border border-[#C2D6CD] rounded-xl p-3 space-y-1">
              <div class="flex items-center justify-between gap-2">
                <span class="font-mono-tech text-xs font-bold text-espresso">${escapeHtml(o.kode_pesanan)} • ${escapeHtml(o.jam_wib)}</span>
                <span class="text-[11px] px-2.5 py-0.5 rounded-full bg-white text-sage-text border border-[#C2D6CD] font-bold">Siap Disajikan</span>
              </div>
              <p class="text-sm font-semibold text-espresso">${escapeHtml(o.nama_kopi)} • ${escapeHtml(o.nama_metode)}</p>
            </div>
          `).join('');
      }
    }

    async function refreshLiveQueue(notify) {
      if (isQueuePolling && !notify) return;
      isQueuePolling = true;
      const controller = new AbortController();
      const timeoutId = setTimeout(() => controller.abort(), 8000);

      try {
        const res = await fetch('/antrean', {
          headers: { Accept: 'application/json' },
          signal: controller.signal,
        });
        if (!res.ok) return;
        const data = await res.json();
        if (!data.success) return;

        const ordersPayload = data.orders || [];
        const queueSig = JSON.stringify(ordersPayload);
        if (queueSig !== lastQueueSig) {
          lastQueueSig = queueSig;
          renderLiveQueue(ordersPayload);
        }

        let stocksChanged = false;
        const stocksSig = JSON.stringify(data.stocks || {});
        if (data.stocks && stocksSig !== lastStocksSig) {
          lastStocksSig = stocksSig;
          stocksChanged = true;
          Object.entries(data.stocks).forEach(([id, gram]) => {
            updateBeanCardStockUI(Number(id), Number(gram));
          });
        }

        const methodStocksSig = JSON.stringify(data.method_stocks || {});
        if (data.method_stocks && methodStocksSig !== lastMethodStocksSig) {
          lastMethodStocksSig = methodStocksSig;
          stocksChanged = true;
          Object.entries(data.method_stocks).forEach(([id, porsi]) => {
            updateMethodStockUI(Number(id), porsi === null ? null : Number(porsi));
          });
        }

        const drawer = document.getElementById('order-drawer');
        if (stocksChanged || (drawer && !drawer.classList.contains('hidden'))) {
          updateOrderCalculator();
        }

        const clockEl = document.getElementById('live-clock-badge');
        if (clockEl && data.server_time) {
          clockEl.textContent = 'Waktu Bar: ' + data.server_time;
        }
        if (notify) {
          showToast('Antrean Disinkronkan', 'Status racikan & stok gramasi sudah diperbarui.');
        }
      } catch (_) {
        // Abaikan error sementara saat polling
      } finally {
        clearTimeout(timeoutId);
        isQueuePolling = false;
      }
    }

    function setActiveNavLink(hash) {
      document.querySelectorAll('#main-nav .nav-link').forEach((link) => {
        const active = link.getAttribute('href') === hash;
        link.classList.toggle('bg-espresso', active);
        link.classList.toggle('text-cream', active);
        link.classList.toggle('text-muted', !active);
        link.classList.toggle('hover:text-espresso', !active);
      });
    }

    document.addEventListener('DOMContentLoaded', () => {
      updateOrderCalculator();
      setInterval(() => {
        if (!document.hidden) {
          refreshLiveQueue(false);
        }
      }, 5000);
      document.addEventListener('visibilitychange', () => {
        if (!document.hidden) {
          refreshLiveQueue(false);
        }
      });
      document.querySelectorAll('#main-nav .nav-link').forEach((link) => {
        link.addEventListener('click', () => setActiveNavLink(link.getAttribute('href')));
      });
      document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
          closeOrderDrawer();
        }
      });
    });
  </script>
</body>
</html>
