<?php
// laporan/outstanding.php - Daftar Pekerjaan Belum Selesai (Outstanding) Lintas Shift
$current_page = 'outstanding';
$page_title   = 'Outstanding Tasks Lintas Shift';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_login();
$user = current_user();

// Quick status update (POST + CSRF)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = $_POST['action'] ?? '';
    if ($action === 'update_status') {
        $taskId    = (int)($_POST['task_id'] ?? 0);
        $newStatus = trim($_POST['new_status'] ?? '');
        $allowedSt = ['Belum Mulai', 'Berjalan', 'Tertunda', 'Selesai'];

        if ($taskId > 0 && in_array($newStatus, $allowedSt, true)) {
            $stmtChk = $pdo->prepare("
                SELECT p.id, p.no_tiket, p.pekerjaan_masalah, l.nomor_laporan
                FROM laporan_pekerjaan p
                JOIN laporan_serah_terima l ON l.id = p.laporan_id
                WHERE p.id = :id LIMIT 1
            ");
            $stmtChk->execute(['id' => $taskId]);
            $row = $stmtChk->fetch();

            if ($row) {
                $pdo->prepare("UPDATE laporan_pekerjaan SET status = :st WHERE id = :id")
                    ->execute(['st' => $newStatus, 'id' => $taskId]);

                require_once __DIR__ . '/../includes/audit_helper.php';
                $label = $row['no_tiket'] ?: mb_strimwidth($row['pekerjaan_masalah'], 0, 40, '...');
                log_activity($pdo, 'TASK_STATUS_UPDATE', "Mengubah status tugas [{$label}] ({$row['nomor_laporan']}) menjadi '{$newStatus}'.");

                flash_set('success', "Status pekerjaan berhasil diperbarui menjadi '{$newStatus}'.");
            }
        }
    }
    $qs = $_SERVER['QUERY_STRING'] ? ('?' . $_SERVER['QUERY_STRING']) : '';
    header('Location: ' . BASE_URL . 'laporan/outstanding' . $qs);
    exit;
}

// Filters
$search   = trim($_GET['search'] ?? '');
$prio     = trim($_GET['prioritas'] ?? '');
$status   = trim($_GET['status'] ?? '');
$lokasiId = (int)($_GET['lokasi_id'] ?? 0);

$lokasis = $pdo->query("SELECT id, nama_lokasi FROM master_lokasi ORDER BY nama_lokasi ASC")->fetchAll();

// Base latest-per-ticket subquery (excluding DRAFT reports)
$where  = ["p.status != 'Selesai'", "l.status_validasi != 'DRAFT'"];
$params = [];

if ($search !== '') {
    $where[] = "(p.no_tiket LIKE :s1 OR p.pekerjaan_masalah LIKE :s2 OR p.pic LIKE :s3 OR l.nomor_laporan LIKE :s4 OR p.kondisi_tindak_lanjut LIKE :s5)";
    $like = "%{$search}%";
    $params['s1'] = $like;
    $params['s2'] = $like;
    $params['s3'] = $like;
    $params['s4'] = $like;
    $params['s5'] = $like;
}
if ($prio !== '') {
    $where[] = "p.prioritas = :prio";
    $params['prio'] = $prio;
}
if ($status !== '') {
    $where[] = "p.status = :st";
    $params['st'] = $status;
}
if ($lokasiId > 0) {
    $where[] = "l.lokasi_id = :lok";
    $params['lok'] = $lokasiId;
}

$whereSql = implode(' AND ', $where);

$stmt = $pdo->prepare("
    SELECT p.*,
           l.nomor_laporan, l.tanggal, l.jam_serah_terima, l.status_validasi,
           m.nama_lokasi, s.nama_shift
    FROM laporan_pekerjaan p
    JOIN laporan_serah_terima l ON l.id = p.laporan_id
    JOIN master_lokasi m ON m.id = l.lokasi_id
    JOIN master_shift s ON s.id = l.shift_id
    WHERE p.id IN (
        SELECT MAX(p2.id)
        FROM laporan_pekerjaan p2
        JOIN laporan_serah_terima l2 ON l2.id = p2.laporan_id
        WHERE l2.status_validasi != 'DRAFT'
        GROUP BY CASE WHEN p2.no_tiket IS NOT NULL AND p2.no_tiket != '' THEN p2.no_tiket ELSE CONCAT('ID_', p2.id) END
    )
    AND {$whereSql}
    ORDER BY FIELD(p.prioritas, 'Tinggi / Kritis', 'Sedang', 'Rendah'), l.tanggal DESC, p.id DESC
");
$stmt->execute($params);
$tasks = $stmt->fetchAll();

// Summary counters from unfiltered active set
$allActive = $pdo->query("
    SELECT p.prioritas, p.status
    FROM laporan_pekerjaan p
    JOIN laporan_serah_terima l ON l.id = p.laporan_id
    WHERE p.id IN (
        SELECT MAX(p2.id)
        FROM laporan_pekerjaan p2
        JOIN laporan_serah_terima l2 ON l2.id = p2.laporan_id
        WHERE l2.status_validasi != 'DRAFT'
        GROUP BY CASE WHEN p2.no_tiket IS NOT NULL AND p2.no_tiket != '' THEN p2.no_tiket ELSE CONCAT('ID_', p2.id) END
    )
    AND p.status != 'Selesai'
")->fetchAll();

$cntTotal    = count($allActive);
$cntKritis   = 0;
$cntTertunda = 0;
$cntBerjalan = 0;
foreach ($allActive as $a) {
    if ($a['prioritas'] === 'Tinggi / Kritis') $cntKritis++;
    if ($a['status'] === 'Tertunda') $cntTertunda++;
    if ($a['status'] === 'Berjalan') $cntBerjalan++;
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="space-y-6 w-full animate-stagger-1 pb-8">

  <!-- Header -->
  <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
    <div>
      <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-[#efeffb] dark:bg-indigo-950/60 text-[#6558f5] dark:text-indigo-300 text-xs font-bold mb-2">
        <i class="ph-bold ph-list-checks"></i>
        <span>Monitoring Tindak Lanjut Lintas Shift</span>
      </div>
      <h2 class="text-2xl sm:text-3xl font-extrabold text-[#181b2c] dark:text-white tracking-tight flex items-center gap-2.5">
        <i class="ph-fill ph-clipboard-text text-[#6558f5]"></i>
        <span>Outstanding Tasks</span>
      </h2>
      <p class="text-xs sm:text-sm text-slate-500 dark:text-slate-400 mt-1">
        Daftar pekerjaan lintas shift yang belum selesai (berdasarkan status terbaru tiap tiket/tugas)
      </p>
    </div>

    <a href="<?= BASE_URL ?>laporan/create"
       class="px-5 py-3 rounded-2xl bg-[#6558f5] hover:bg-[#5244e8] active:scale-95 text-white font-extrabold text-xs shadow-md hover:shadow-lg transition flex items-center gap-2 self-start sm:self-auto">
      <i class="ph-bold ph-arrow-bend-down-right text-base"></i>
      <span>Oper ke Shift Baru</span>
    </a>
  </div>

  <!-- 4 KPI Pills -->
  <div class="grid grid-cols-2 lg:grid-cols-4 gap-3.5">
    <div class="p-4 rounded-[22px] bg-white dark:bg-[#1b1e30] border border-slate-100 dark:border-slate-800/80 shadow-card flex items-center justify-between">
      <div>
        <div class="text-[10.5px] font-extrabold uppercase tracking-wider text-slate-400">Total Aktif</div>
        <div class="text-2xl font-black text-[#181b2c] dark:text-white mt-0.5"><?= $cntTotal ?></div>
      </div>
      <div class="w-10 h-10 rounded-xl bg-[#efeffb] dark:bg-indigo-950/60 text-[#6558f5] dark:text-indigo-300 flex items-center justify-center text-lg">
        <i class="ph-fill ph-list-checks"></i>
      </div>
    </div>

    <div class="p-4 rounded-[22px] bg-white dark:bg-[#1b1e30] border <?= $cntKritis > 0 ? 'border-rose-300 dark:border-rose-800' : 'border-slate-100 dark:border-slate-800/80' ?> shadow-card flex items-center justify-between">
      <div>
        <div class="text-[10.5px] font-extrabold uppercase tracking-wider text-slate-400">Tinggi / Kritis</div>
        <div class="text-2xl font-black <?= $cntKritis > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-[#181b2c] dark:text-white' ?> mt-0.5"><?= $cntKritis ?></div>
      </div>
      <div class="w-10 h-10 rounded-xl bg-rose-50 dark:bg-rose-950/60 text-rose-600 dark:text-rose-400 flex items-center justify-center text-lg">
        <i class="ph-fill ph-warning-circle"></i>
      </div>
    </div>

    <div class="p-4 rounded-[22px] bg-white dark:bg-[#1b1e30] border border-slate-100 dark:border-slate-800/80 shadow-card flex items-center justify-between">
      <div>
        <div class="text-[10.5px] font-extrabold uppercase tracking-wider text-slate-400">Berjalan</div>
        <div class="text-2xl font-black text-blue-600 dark:text-blue-400 mt-0.5"><?= $cntBerjalan ?></div>
      </div>
      <div class="w-10 h-10 rounded-xl bg-blue-50 dark:bg-blue-950/60 text-blue-600 dark:text-blue-400 flex items-center justify-center text-lg">
        <i class="ph-fill ph-arrows-clockwise"></i>
      </div>
    </div>

    <div class="p-4 rounded-[22px] bg-white dark:bg-[#1b1e30] border border-slate-100 dark:border-slate-800/80 shadow-card flex items-center justify-between">
      <div>
        <div class="text-[10.5px] font-extrabold uppercase tracking-wider text-slate-400">Tertunda</div>
        <div class="text-2xl font-black text-amber-600 dark:text-amber-400 mt-0.5"><?= $cntTertunda ?></div>
      </div>
      <div class="w-10 h-10 rounded-xl bg-amber-50 dark:bg-amber-950/60 text-amber-600 dark:text-amber-400 flex items-center justify-center text-lg">
        <i class="ph-fill ph-hourglass-medium"></i>
      </div>
    </div>
  </div>

  <!-- Filter Card -->
  <div class="p-4 sm:p-5 rounded-[24px] bg-white dark:bg-[#1b1e30] border border-slate-100 dark:border-slate-800/80 shadow-feature">
    <form method="GET" action="" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-12 gap-3 text-xs items-end">
      <div class="sm:col-span-2 lg:col-span-4">
        <label class="block text-[11px] font-bold text-slate-500 dark:text-slate-400 uppercase tracking-wider mb-1">Cari Tiket / Pekerjaan / PIC</label>
        <div class="relative">
          <i class="ph-bold ph-magnifying-glass text-slate-400 absolute left-3 top-1/2 -translate-y-1/2"></i>
          <input type="text" name="search" value="<?= sanitize($search) ?>" placeholder="No. tiket, uraian, PIC, no. laporan..."
                 class="w-full pl-9 pr-3 py-2 rounded-xl bg-[#f7f7fb] dark:bg-[#151828] border border-slate-200/80 dark:border-slate-700 focus:ring-2 focus:ring-[#6558f5]/40 focus:outline-none" />
        </div>
      </div>

      <div class="lg:col-span-2">
        <label class="block text-[11px] font-bold text-slate-500 dark:text-slate-400 uppercase tracking-wider mb-1">Prioritas</label>
        <select name="prioritas" class="w-full px-3 py-2 rounded-xl bg-[#f7f7fb] dark:bg-[#151828] border border-slate-200/80 dark:border-slate-700 font-semibold">
          <option value="">Semua Prioritas</option>
          <option value="Tinggi / Kritis" <?= $prio === 'Tinggi / Kritis' ? 'selected' : '' ?>>Tinggi / Kritis</option>
          <option value="Sedang" <?= $prio === 'Sedang' ? 'selected' : '' ?>>Sedang</option>
          <option value="Rendah" <?= $prio === 'Rendah' ? 'selected' : '' ?>>Rendah</option>
        </select>
      </div>

      <div class="lg:col-span-2">
        <label class="block text-[11px] font-bold text-slate-500 dark:text-slate-400 uppercase tracking-wider mb-1">Status</label>
        <select name="status" class="w-full px-3 py-2 rounded-xl bg-[#f7f7fb] dark:bg-[#151828] border border-slate-200/80 dark:border-slate-700 font-semibold">
          <option value="">Semua Aktif</option>
          <option value="Belum Mulai" <?= $status === 'Belum Mulai' ? 'selected' : '' ?>>Belum Mulai</option>
          <option value="Berjalan" <?= $status === 'Berjalan' ? 'selected' : '' ?>>Berjalan</option>
          <option value="Tertunda" <?= $status === 'Tertunda' ? 'selected' : '' ?>>Tertunda</option>
        </select>
      </div>

      <div class="lg:col-span-2">
        <label class="block text-[11px] font-bold text-slate-500 dark:text-slate-400 uppercase tracking-wider mb-1">Lokasi</label>
        <select name="lokasi_id" class="w-full px-3 py-2 rounded-xl bg-[#f7f7fb] dark:bg-[#151828] border border-slate-200/80 dark:border-slate-700 font-semibold">
          <option value="0">Semua Lokasi</option>
          <?php foreach ($lokasis as $l): ?>
            <option value="<?= (int)$l['id'] ?>" <?= $lokasiId === (int)$l['id'] ? 'selected' : '' ?>><?= sanitize($l['nama_lokasi']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="lg:col-span-2 flex items-center gap-1.5">
        <button type="submit" class="flex-1 py-2 px-3 rounded-xl bg-[#6558f5] hover:bg-[#5244e8] text-white font-extrabold transition cursor-pointer">
          Filter
        </button>
        <?php if ($search !== '' || $prio !== '' || $status !== '' || $lokasiId > 0): ?>
          <a href="<?= BASE_URL ?>laporan/outstanding" class="px-3 py-2 rounded-xl bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300 font-bold hover:bg-slate-200 transition" title="Reset Filter">
            <i class="ph-bold ph-arrow-counter-clockwise"></i>
          </a>
        <?php endif; ?>
      </div>
    </form>
  </div>

  <!-- Task List -->
  <div class="bg-white dark:bg-[#1b1e30] rounded-[26px] border border-slate-100 dark:border-slate-800/80 shadow-feature overflow-hidden">
    <?php if (empty($tasks)): ?>
      <div class="py-14 px-6 text-center text-slate-400">
        <i class="ph-fill ph-check-circle text-4xl text-emerald-500 mb-2 block"></i>
        <p class="text-sm font-bold text-slate-600 dark:text-slate-300">Tidak ada pekerjaan outstanding yang cocok.</p>
        <p class="text-xs mt-1">Semua pekerjaan tercatat sudah selesai atau coba ubah filter pencarian.</p>
      </div>
    <?php else: ?>
      <!-- Mobile Card View -->
      <div class="sm:hidden divide-y divide-slate-100 dark:divide-slate-800">
        <?php foreach ($tasks as $t): ?>
          <div class="p-4 space-y-2.5">
            <div class="flex items-start justify-between gap-2">
              <div>
                <span class="font-mono text-xs font-extrabold text-[#6558f5] dark:text-indigo-300"><?= sanitize($t['no_tiket'] ?: 'TUGAS') ?></span>
                <div class="text-[10.5px] text-slate-400"><?= sanitize($t['nomor_laporan']) ?> • <?= format_tanggal($t['tanggal']) ?></div>
              </div>
              <?= badge_prioritas($t['prioritas']) ?>
            </div>
            <p class="text-xs font-bold text-[#181b2c] dark:text-white leading-snug"><?= sanitize($t['pekerjaan_masalah']) ?></p>
            <?php if (!empty($t['kondisi_tindak_lanjut'])): ?>
              <p class="text-[11px] text-slate-500 dark:text-slate-400"><?= sanitize($t['kondisi_tindak_lanjut']) ?></p>
            <?php endif; ?>
            <div class="flex items-center justify-between text-[11px] text-slate-400">
              <span>PIC: <strong class="text-slate-700 dark:text-slate-200"><?= sanitize($t['pic'] ?: '-') ?></strong></span>
              <span>Target: <strong class="text-slate-700 dark:text-slate-200"><?= sanitize($t['target_selesai'] ?: '-') ?></strong></span>
            </div>
            <div class="flex items-center justify-between gap-2 pt-1">
              <form method="POST" action="" class="flex items-center gap-1.5">
                <input type="hidden" name="action" value="update_status" />
                <input type="hidden" name="task_id" value="<?= (int)$t['id'] ?>" />
                <select name="new_status" onchange="this.form.submit()" class="px-2.5 py-1.5 rounded-xl bg-[#f7f7fb] dark:bg-[#151828] border border-slate-200 dark:border-slate-700 text-[11px] font-bold">
                  <?php foreach (['Belum Mulai', 'Berjalan', 'Tertunda', 'Selesai'] as $stOpt): ?>
                    <option value="<?= $stOpt ?>" <?= $t['status'] === $stOpt ? 'selected' : '' ?>><?= $stOpt ?></option>
                  <?php endforeach; ?>
                </select>
              </form>
              <div class="flex items-center gap-1.5">
                <a href="<?= BASE_URL ?>laporan/detail?id=<?= (int)$t['laporan_id'] ?>" class="px-2.5 py-1.5 rounded-xl bg-slate-100 dark:bg-slate-800 text-[11px] font-bold">Detail</a>
                <a href="<?= BASE_URL ?>laporan/create?carry_from=<?= (int)$t['laporan_id'] ?>" class="px-2.5 py-1.5 rounded-xl bg-[#6558f5] text-white text-[11px] font-bold">Oper</a>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>

      <!-- Desktop Table View -->
      <div class="hidden sm:block overflow-x-auto">
        <table class="w-full text-left text-xs">
          <thead class="bg-[#f7f7fb] dark:bg-[#151828] text-slate-500 uppercase font-extrabold text-[10px] tracking-wider border-b border-slate-100 dark:border-slate-800">
            <tr>
              <th class="py-3.5 px-4">Tiket &amp; Laporan</th>
              <th class="py-3.5 px-4">Pekerjaan / Tindak Lanjut</th>
              <th class="py-3.5 px-3">Prioritas</th>
              <th class="py-3.5 px-3">PIC &amp; Target</th>
              <th class="py-3.5 px-3">Ubah Status</th>
              <th class="py-3.5 px-4 text-center">Aksi</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100 dark:divide-slate-800/80 font-medium">
            <?php foreach ($tasks as $t): ?>
              <tr class="hover:bg-[#f7f7fb] dark:hover:bg-slate-800/40 transition-colors">
                <td class="py-3.5 px-4 align-top whitespace-nowrap">
                  <div class="font-mono font-extrabold text-[#6558f5] dark:text-indigo-300"><?= sanitize($t['no_tiket'] ?: 'TUGAS') ?></div>
                  <a href="<?= BASE_URL ?>laporan/detail?id=<?= (int)$t['laporan_id'] ?>" class="text-[11px] text-slate-400 hover:text-[#6558f5] hover:underline font-mono">
                    <?= sanitize($t['nomor_laporan']) ?>
                  </a>
                  <div class="text-[10.5px] text-slate-400 mt-0.5"><?= format_tanggal($t['tanggal']) ?> • <?= sanitize($t['nama_lokasi']) ?></div>
                </td>
                <td class="py-3.5 px-4 align-top max-w-md">
                  <div class="font-bold text-[#181b2c] dark:text-white leading-snug"><?= sanitize($t['pekerjaan_masalah']) ?></div>
                  <?php if (!empty($t['kondisi_tindak_lanjut'])): ?>
                    <div class="text-[11px] text-slate-500 dark:text-slate-400 mt-1"><?= sanitize($t['kondisi_tindak_lanjut']) ?></div>
                  <?php endif; ?>
                </td>
                <td class="py-3.5 px-3 align-top whitespace-nowrap">
                  <?= badge_prioritas($t['prioritas']) ?>
                </td>
                <td class="py-3.5 px-3 align-top whitespace-nowrap text-[11px]">
                  <div class="font-bold text-slate-700 dark:text-slate-200"><?= sanitize($t['pic'] ?: '-') ?></div>
                  <div class="text-slate-400">Target: <?= sanitize($t['target_selesai'] ?: '-') ?></div>
                </td>
                <td class="py-3.5 px-3 align-top whitespace-nowrap">
                  <form method="POST" action="">
                    <input type="hidden" name="action" value="update_status" />
                    <input type="hidden" name="task_id" value="<?= (int)$t['id'] ?>" />
                    <select name="new_status" onchange="this.form.submit()"
                            class="px-2.5 py-1.5 rounded-xl bg-[#f7f7fb] dark:bg-[#151828] border border-slate-200 dark:border-slate-700 text-[11px] font-bold cursor-pointer">
                      <?php foreach (['Belum Mulai', 'Berjalan', 'Tertunda', 'Selesai'] as $stOpt): ?>
                        <option value="<?= $stOpt ?>" <?= $t['status'] === $stOpt ? 'selected' : '' ?>><?= $stOpt ?></option>
                      <?php endforeach; ?>
                    </select>
                  </form>
                </td>
                <td class="py-3.5 px-4 align-top text-center whitespace-nowrap">
                  <div class="inline-flex items-center gap-1.5">
                    <a href="<?= BASE_URL ?>laporan/detail?id=<?= (int)$t['laporan_id'] ?>" title="Lihat Laporan"
                       class="p-2 rounded-xl bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300 hover:bg-indigo-50 hover:text-[#6558f5] transition">
                      <i class="ph-bold ph-eye text-sm"></i>
                    </a>
                    <a href="<?= BASE_URL ?>laporan/create?carry_from=<?= (int)$t['laporan_id'] ?>" title="Oper ke Shift Baru"
                       class="px-2.5 py-1.5 rounded-xl bg-[#efeffb] dark:bg-indigo-950/60 text-[#6558f5] dark:text-indigo-300 hover:bg-[#6558f5] hover:text-white text-[11px] font-extrabold transition flex items-center gap-1">
                      <i class="ph-bold ph-arrow-bend-down-right"></i>
                      <span>Oper</span>
                    </a>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
