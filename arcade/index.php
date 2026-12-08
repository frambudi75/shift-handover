<?php
// arcade/index.php - Break Room & Arcade Shift (Mini Games, Monthly Leaderboard, Ambient Sound & Break Timer)
$current_page = 'arcade';
$page_title   = 'Break Room & Arcade Shift';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_login();
$user   = current_user();
$userId = (int)$user['id'];

// Ensure leaderboard table exists (safe idempotent DDL)
$pdo->exec("
    CREATE TABLE IF NOT EXISTS arcade_scores (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        game_key VARCHAR(32) NOT NULL,
        score INT NOT NULL DEFAULT 0,
        month_key CHAR(7) NOT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_user_game_month (user_id, game_key, month_key),
        INDEX idx_game_month_score (game_key, month_key, score DESC)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$monthKey = date('Y-m');
$allowedGames = ['snake', 'reaction', 'chess'];

// AJAX: Save score & return updated leaderboard
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    require_csrf(true);

    $action  = $_POST['action'] ?? '';
    $gameKey = $_POST['game_key'] ?? '';
    $score   = (int)($_POST['score'] ?? 0);

    if ($action === 'save_score' && in_array($gameKey, $allowedGames, true) && $score > 0 && $score <= 1000000) {
        $stmt = $pdo->prepare("
            INSERT INTO arcade_scores (user_id, game_key, score, month_key)
            VALUES (:uid, :gk, :sc, :mk)
            ON DUPLICATE KEY UPDATE
                score = IF(VALUES(score) > score, VALUES(score), score),
                updated_at = NOW()
        ");
        $stmt->execute([
            'uid' => $userId,
            'gk'  => $gameKey,
            'sc'  => $score,
            'mk'  => $monthKey,
        ]);

        $lbStmt = $pdo->prepare("
            SELECT a.user_id, a.score, u.nama_lengkap, u.username, u.jabatan
            FROM arcade_scores a
            JOIN users u ON u.id = a.user_id
            WHERE a.game_key = :gk AND a.month_key = :mk
            ORDER BY a.score DESC, a.updated_at ASC
            LIMIT 10
        ");
        $lbStmt->execute(['gk' => $gameKey, 'mk' => $monthKey]);
        echo json_encode(['success' => true, 'leaderboard' => $lbStmt->fetchAll()]);
        exit;
    }

    echo json_encode(['success' => false, 'message' => 'Data skor tidak valid.']);
    exit;
}

// Fetch initial monthly leaderboards for all games
$leaderboards = [];
foreach ($allowedGames as $gk) {
    $lbStmt = $pdo->prepare("
        SELECT a.user_id, a.score, u.nama_lengkap, u.username, u.jabatan
        FROM arcade_scores a
        JOIN users u ON u.id = a.user_id
        WHERE a.game_key = :gk AND a.month_key = :mk
        ORDER BY a.score DESC, a.updated_at ASC
        LIMIT 10
    ");
    $lbStmt->execute(['gk' => $gk, 'mk' => $monthKey]);
    $leaderboards[$gk] = $lbStmt->fetchAll();
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="space-y-6 w-full animate-stagger-1 pb-8">

  <!-- Header -->
  <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
    <div>
      <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-[#efeffb] dark:bg-indigo-950/60 text-[#6558f5] dark:text-indigo-300 text-xs font-bold mb-2">
        <i class="ph-bold ph-coffee"></i>
        <span>Selingan Istirahat &amp; Anti-Ngantuk Shift</span>
      </div>
      <h2 class="text-2xl sm:text-3xl font-extrabold text-[#181b2c] dark:text-white tracking-tight flex items-center gap-2.5">
        <i class="ph-fill ph-game-controller text-[#6558f5]"></i>
        <span>Break Room &amp; Arcade Shift</span>
      </h2>
      <p class="text-xs sm:text-sm text-slate-500 dark:text-slate-400 mt-1">
        Mini game ringan, leaderboard bulanan antar petugas, suara ambient Web Audio, dan timer istirahat.
      </p>
    </div>

    <div class="px-4 py-2 rounded-2xl bg-white dark:bg-[#1b1e30] border border-slate-100 dark:border-slate-800 shadow-card text-xs font-extrabold text-slate-600 dark:text-slate-300 flex items-center gap-2 self-start sm:self-auto">
      <i class="ph-fill ph-trophy text-amber-500 text-base"></i>
      <span>Periode: <?= date('F Y') ?></span>
    </div>
  </div>

  <!-- Main Grid: Game Area (Left 8 cols) + Ambient/Timer & Leaderboard (Right 4 cols) -->
  <div class="grid grid-cols-1 xl:grid-cols-12 gap-5 items-start">

    <!-- Left: Game Switcher & Canvas -->
    <div class="xl:col-span-8 bg-white dark:bg-[#1b1e30] rounded-[26px] border border-slate-100 dark:border-slate-800/80 shadow-feature p-5 sm:p-6 space-y-5">
      <!-- Game Tabs -->
      <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 dark:border-slate-800 pb-4">
        <div class="flex items-center gap-2 flex-wrap">
          <button type="button" onclick="switchArcadeGame('snake')" id="tab-snake"
                  class="arcade-tab px-4 py-2 rounded-xl text-xs font-extrabold bg-[#6558f5] text-white shadow-sm transition flex items-center gap-1.5 cursor-pointer">
            <i class="ph-bold ph-sparkle"></i>
            <span>Snake Neon</span>
          </button>
          <button type="button" onclick="switchArcadeGame('reaction')" id="tab-reaction"
                  class="arcade-tab px-4 py-2 rounded-xl text-xs font-extrabold bg-[#f7f7fb] dark:bg-[#151828] text-slate-600 dark:text-slate-300 border border-slate-200/80 dark:border-slate-700 transition flex items-center gap-1.5 cursor-pointer">
            <i class="ph-bold ph-lightning"></i>
            <span>Tes Fokus</span>
          </button>
          <button type="button" onclick="switchArcadeGame('chess')" id="tab-chess"
                  class="arcade-tab px-4 py-2 rounded-xl text-xs font-extrabold bg-[#f7f7fb] dark:bg-[#151828] text-slate-600 dark:text-slate-300 border border-slate-200/80 dark:border-slate-700 transition flex items-center gap-1.5 cursor-pointer">
            <i class="ph-bold ph-crown"></i>
            <span>Catur Pro AI</span>
          </button>
        </div>

        <div class="flex items-center gap-3 text-xs font-extrabold">
          <span class="text-slate-400">Skor: <strong id="currentScoreDisplay" class="text-[#6558f5] dark:text-indigo-300 text-sm">0</strong></span>
        </div>
      </div>

      <!-- 1. SNAKE NEON -->
      <div id="panel-snake" class="arcade-panel flex flex-col items-center gap-4">
        <canvas id="snakeCanvas" width="360" height="360"
                class="rounded-2xl bg-[#131522] border-2 border-slate-200 dark:border-slate-700 shadow-inner max-w-full"></canvas>
        <div class="flex flex-wrap items-center justify-center gap-2">
          <button type="button" onclick="startSnake()"
                  class="px-5 py-2 rounded-xl bg-[#6558f5] hover:bg-[#5244e8] text-white text-xs font-extrabold shadow-sm transition cursor-pointer">
            Mulai / Ulangi Snake
          </button>
          <span class="text-[11px] text-slate-400">Gunakan tombol Panah / WASD atau D-Pad di bawah</span>
        </div>
        <!-- Mobile D-Pad -->
        <div class="grid grid-cols-3 gap-1.5 w-36 sm:hidden">
          <div></div>
          <button type="button" onclick="setSnakeDir(0,-1)" class="p-3 rounded-xl bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-200 flex justify-center"><i class="ph-bold ph-arrow-up"></i></button>
          <div></div>
          <button type="button" onclick="setSnakeDir(-1,0)" class="p-3 rounded-xl bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-200 flex justify-center"><i class="ph-bold ph-arrow-left"></i></button>
          <button type="button" onclick="setSnakeDir(0,1)" class="p-3 rounded-xl bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-200 flex justify-center"><i class="ph-bold ph-arrow-down"></i></button>
          <button type="button" onclick="setSnakeDir(1,0)" class="p-3 rounded-xl bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-200 flex justify-center"><i class="ph-bold ph-arrow-right"></i></button>
        </div>
      </div>

      <!-- 2. REACTION SPEED TEST -->
      <div id="panel-reaction" class="arcade-panel hidden flex flex-col items-center gap-4">
        <button type="button" id="reactionPad" onclick="handleReactionClick()"
                class="w-full max-w-md h-64 rounded-3xl bg-[#6558f5] text-white flex flex-col items-center justify-center gap-2 p-6 text-center shadow-lg transition-colors cursor-pointer select-none">
          <i class="ph-fill ph-lightning text-4xl"></i>
          <span id="reactionTitle" class="text-lg font-extrabold">Klik untuk Mulai Tes Fokus</span>
          <span id="reactionSub" class="text-xs text-white/80">Tunggu warna berubah menjadi HIJAU, lalu klik secepat mungkin!</span>
        </button>
        <p class="text-[11px] text-slate-400">Skor Fokus = 1000 - waktu reaksi (ms). Makin cepat reaksi, makin tinggi skor!</p>
      </div>

      <!-- 3. CATUR PRO AI -->
      <div id="panel-chess" class="arcade-panel hidden space-y-4">
        <!-- Toolbar -->
        <div class="flex flex-wrap items-center justify-between gap-2 bg-[#f7f7fb] dark:bg-[#151828] p-3 rounded-2xl border border-slate-200/70 dark:border-slate-800">
          <div class="flex flex-wrap items-center gap-2">
            <select id="chessDifficulty" class="px-3 py-1.5 rounded-xl bg-white dark:bg-[#1b1e30] border border-slate-200 dark:border-slate-700 text-xs font-bold cursor-pointer">
              <option value="2">AI: Santai (Depth 2)</option>
              <option value="3" selected>AI: Tantangan (Depth 3)</option>
              <option value="4">AI: Master (Depth 4)</option>
            </select>
            <select id="chessPlayerColor" onchange="initChessGame()" class="px-3 py-1.5 rounded-xl bg-white dark:bg-[#1b1e30] border border-slate-200 dark:border-slate-700 text-xs font-bold cursor-pointer">
              <option value="w" selected>Main: Putih</option>
              <option value="b">Main: Hitam</option>
            </select>
          </div>
          <div class="flex items-center gap-1.5">
            <button type="button" onclick="undoChessMove()" class="px-3 py-1.5 rounded-xl bg-white dark:bg-[#1b1e30] border border-slate-200 dark:border-slate-700 text-xs font-bold text-slate-700 dark:text-slate-200 hover:border-[#6558f5] transition cursor-pointer">
              Undo
            </button>
            <button type="button" onclick="initChessGame()" class="px-3.5 py-1.5 rounded-xl bg-[#6558f5] hover:bg-[#5244e8] text-white text-xs font-extrabold transition cursor-pointer">
              Game Baru
            </button>
          </div>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-12 gap-4 items-start">
          <!-- Chessboard Column -->
          <div class="lg:col-span-7 flex flex-col items-center gap-2.5">
            <div id="chessStatusBar" class="w-full max-w-[400px] px-3.5 py-2 rounded-xl bg-indigo-50 dark:bg-indigo-950/50 text-[#6558f5] dark:text-indigo-300 text-xs font-extrabold flex items-center justify-between">
              <span id="chessStatusText">Giliran Anda (Putih)</span>
              <span id="chessTurnBadge" class="text-[10px] px-2 py-0.5 rounded-full bg-white dark:bg-[#1b1e30]">Langkah #1</span>
            </div>

            <div class="relative w-full max-w-[400px] aspect-square rounded-2xl overflow-hidden border-2 border-slate-300 dark:border-slate-700 shadow-lg select-none">
              <div id="chessBoard" class="grid grid-cols-8 grid-rows-8 w-full h-full"></div>

              <!-- Pawn Promotion Overlay -->
              <div id="chessPromoModal" class="hidden absolute inset-0 bg-slate-900/75 backdrop-blur-xs flex flex-col items-center justify-center gap-3 z-20 p-4">
                <p class="text-white text-xs font-extrabold">Pilih Promosi Pion:</p>
                <div class="flex items-center gap-2">
                  <button type="button" onclick="finishPromotion('q')" class="w-12 h-12 rounded-xl bg-white text-slate-900 text-2xl font-bold hover:scale-110 transition cursor-pointer">♕</button>
                  <button type="button" onclick="finishPromotion('r')" class="w-12 h-12 rounded-xl bg-white text-slate-900 text-2xl font-bold hover:scale-110 transition cursor-pointer">♖</button>
                  <button type="button" onclick="finishPromotion('b')" class="w-12 h-12 rounded-xl bg-white text-slate-900 text-2xl font-bold hover:scale-110 transition cursor-pointer">♗</button>
                  <button type="button" onclick="finishPromotion('n')" class="w-12 h-12 rounded-xl bg-white text-slate-900 text-2xl font-bold hover:scale-110 transition cursor-pointer">♘</button>
                </div>
              </div>
            </div>
          </div>

          <!-- Info & Move History Column -->
          <div class="lg:col-span-5 space-y-3">
            <div class="p-3.5 rounded-2xl bg-[#f7f7fb] dark:bg-[#151828] border border-slate-200/70 dark:border-slate-800 space-y-2">
              <div class="text-[10.5px] font-extrabold uppercase tracking-wider text-slate-400">Bidak Tertangkap</div>
              <div class="flex items-center justify-between text-sm">
                <span id="chessCapWhite" class="tracking-tight min-h-[20px]">—</span>
                <span id="chessMatAdv" class="text-[11px] font-mono font-extrabold text-[#6558f5] dark:text-indigo-300"></span>
              </div>
              <div id="chessCapBlack" class="text-sm tracking-tight min-h-[20px]">—</div>
            </div>

            <div class="p-3.5 rounded-2xl bg-[#f7f7fb] dark:bg-[#151828] border border-slate-200/70 dark:border-slate-800">
              <div class="text-[10.5px] font-extrabold uppercase tracking-wider text-slate-400 mb-2">Riwayat Langkah</div>
              <div id="chessMoveHistory" class="max-h-56 overflow-y-auto text-[11px] font-mono space-y-1 text-slate-700 dark:text-slate-300">
                <p class="text-slate-400 italic">Belum ada langkah.</p>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- Right: Ambient Sound, Break Timer & Monthly Leaderboard -->
    <div class="xl:col-span-4 space-y-5">

      <!-- Ambient Sound (Web Audio API) -->
      <div class="bg-white dark:bg-[#1b1e30] rounded-[26px] border border-slate-100 dark:border-slate-800/80 shadow-feature p-5 space-y-3.5">
        <div class="flex items-center justify-between">
          <h3 class="text-sm font-extrabold text-[#181b2c] dark:text-white flex items-center gap-2">
            <i class="ph-fill ph-headphones text-[#6558f5]"></i>
            <span>Ambient Sound (Fokus)</span>
          </h3>
          <span id="ambientStatusBadge" class="text-[10px] font-extrabold px-2.5 py-0.5 rounded-full bg-slate-100 dark:bg-slate-800 text-slate-500">OFF</span>
        </div>

        <div class="grid grid-cols-2 gap-2">
          <button type="button" onclick="toggleAmbient('lofi', this)" class="amb-btn px-2.5 py-2 rounded-xl bg-[#f7f7fb] dark:bg-[#151828] border border-slate-200/80 dark:border-slate-700 text-[11px] font-extrabold text-slate-600 dark:text-slate-300 hover:border-[#6558f5] transition cursor-pointer">
            🎵 Lo-Fi Chill
          </button>
          <button type="button" onclick="toggleAmbient('rain', this)" class="amb-btn px-2.5 py-2 rounded-xl bg-[#f7f7fb] dark:bg-[#151828] border border-slate-200/80 dark:border-slate-700 text-[11px] font-extrabold text-slate-600 dark:text-slate-300 hover:border-[#6558f5] transition cursor-pointer">
            🌧️ Hujan
          </button>
          <button type="button" onclick="toggleAmbient('white', this)" class="amb-btn px-2.5 py-2 rounded-xl bg-[#f7f7fb] dark:bg-[#151828] border border-slate-200/80 dark:border-slate-700 text-[11px] font-extrabold text-slate-600 dark:text-slate-300 hover:border-[#6558f5] transition cursor-pointer">
            🌬️ White Noise
          </button>
          <button type="button" onclick="toggleAmbient('brown', this)" class="amb-btn px-2.5 py-2 rounded-xl bg-[#f7f7fb] dark:bg-[#151828] border border-slate-200/80 dark:border-slate-700 text-[11px] font-extrabold text-slate-600 dark:text-slate-300 hover:border-[#6558f5] transition cursor-pointer">
            🌊 Deep Hum
          </button>
        </div>

        <div class="flex items-center gap-2.5">
          <i class="ph-bold ph-speaker-high text-slate-400 text-sm"></i>
          <input type="range" id="ambientVolume" min="0" max="100" value="35" oninput="updateAmbientVolume(this.value)"
                 class="flex-1 accent-[#6558f5] cursor-pointer" />
        </div>
      </div>

      <!-- Break Timer -->
      <div class="bg-white dark:bg-[#1b1e30] rounded-[26px] border border-slate-100 dark:border-slate-800/80 shadow-feature p-5 space-y-3">
        <div class="flex items-center justify-between">
          <h3 class="text-sm font-extrabold text-[#181b2c] dark:text-white flex items-center gap-2">
            <i class="ph-fill ph-timer text-emerald-500"></i>
            <span>Timer Istirahat</span>
          </h3>
          <span id="breakTimerDisplay" class="font-mono text-lg font-black text-[#6558f5]">05:00</span>
        </div>

        <div class="flex items-center gap-1.5">
          <button type="button" onclick="setBreakMinutes(5)" class="flex-1 py-1.5 rounded-xl bg-[#f7f7fb] dark:bg-[#151828] text-slate-700 dark:text-slate-200 text-[11px] font-bold hover:bg-indigo-50 dark:hover:bg-slate-800 cursor-pointer">5m</button>
          <button type="button" onclick="setBreakMinutes(10)" class="flex-1 py-1.5 rounded-xl bg-[#f7f7fb] dark:bg-[#151828] text-slate-700 dark:text-slate-200 text-[11px] font-bold hover:bg-indigo-50 dark:hover:bg-slate-800 cursor-pointer">10m</button>
          <button type="button" onclick="setBreakMinutes(15)" class="flex-1 py-1.5 rounded-xl bg-[#f7f7fb] dark:bg-[#151828] text-slate-700 dark:text-slate-200 text-[11px] font-bold hover:bg-indigo-50 dark:hover:bg-slate-800 cursor-pointer">15m</button>
          <button type="button" id="breakStartBtn" onclick="toggleBreakTimer()" class="px-4 py-1.5 rounded-xl bg-emerald-500 hover:bg-emerald-600 text-white text-[11px] font-extrabold cursor-pointer">Mulai</button>
        </div>
      </div>

      <!-- Monthly Leaderboard -->
      <div class="bg-white dark:bg-[#1b1e30] rounded-[26px] border border-slate-100 dark:border-slate-800/80 shadow-feature p-5 space-y-3">
        <div class="flex items-center justify-between">
          <h3 class="text-sm font-extrabold text-[#181b2c] dark:text-white flex items-center gap-2">
            <i class="ph-fill ph-ranking text-amber-500"></i>
            <span>Leaderboard Bulan Ini</span>
          </h3>
          <span id="lbGameBadge" class="text-[10px] font-extrabold uppercase px-2.5 py-0.5 rounded-full bg-[#efeffb] dark:bg-indigo-950/60 text-[#6558f5] dark:text-indigo-300">Snake Neon</span>
        </div>

        <div id="leaderboardList" class="space-y-2 text-xs">
          <!-- Populated by JS -->
        </div>
      </div>

    </div>
  </div>
</div>

<script>
  const INITIAL_LEADERBOARDS = <?= json_encode($leaderboards, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
  const CURRENT_UID = <?= (int)$userId ?>;
  let activeGame = 'snake';

  function renderLeaderboard(gameKey, rows) {
    const list = document.getElementById('leaderboardList');
    const labels = { snake: 'Snake Neon', reaction: 'Tes Fokus', chess: 'Catur Pro AI' };
    document.getElementById('lbGameBadge').textContent = labels[gameKey] || gameKey;

    if (!rows || rows.length === 0) {
      list.innerHTML = '<p class="text-[11px] text-slate-400 text-center py-4">Belum ada skor bulan ini. Jadilah yang pertama!</p>';
      return;
    }

    list.innerHTML = rows.map((r, idx) => {
      const medal = idx === 0 ? '🥇' : (idx === 1 ? '🥈' : (idx === 2 ? '🥉' : `#${idx + 1}`));
      const isMe = parseInt(r.user_id, 10) === CURRENT_UID;
      return `
        <div class="flex items-center justify-between gap-2 p-2.5 rounded-xl ${isMe ? 'bg-[#efeffb] dark:bg-indigo-950/50 border border-[#6558f5]/30' : 'bg-[#f7f7fb] dark:bg-[#151828]'}">
          <div class="flex items-center gap-2 min-w-0">
            <span class="w-6 text-center font-extrabold shrink-0">${medal}</span>
            <div class="min-w-0">
              <div class="font-extrabold text-[#181b2c] dark:text-white truncate">${String(r.nama_lengkap || r.username)}</div>
              <div class="text-[10px] text-slate-400 truncate">${String(r.jabatan || 'Petugas Shift')}</div>
            </div>
          </div>
          <span class="font-mono font-black text-[#6558f5] dark:text-indigo-300 shrink-0">${parseInt(r.score, 10).toLocaleString('id-ID')}</span>
        </div>
      `;
    }).join('');
  }

  async function submitArcadeScore(gameKey, score) {
    if (!score || score <= 0) return;
    try {
      const fd = new FormData();
      fd.append('action', 'save_score');
      fd.append('game_key', gameKey);
      fd.append('score', String(Math.floor(score)));
      const res = await fetch('<?= BASE_URL ?>arcade/index', { method: 'POST', body: fd });
      const data = await res.json();
      if (data && data.success && Array.isArray(data.leaderboard)) {
        INITIAL_LEADERBOARDS[gameKey] = data.leaderboard;
        if (activeGame === gameKey) renderLeaderboard(gameKey, data.leaderboard);
      }
    } catch (e) {}
  }

  function switchArcadeGame(gameKey) {
    activeGame = gameKey;
    document.querySelectorAll('.arcade-panel').forEach(p => p.classList.add('hidden'));
    document.getElementById('panel-' + gameKey).classList.remove('hidden');
    document.querySelectorAll('.arcade-tab').forEach(t => {
      t.className = 'arcade-tab px-4 py-2 rounded-xl text-xs font-extrabold bg-[#f7f7fb] dark:bg-[#151828] text-slate-600 dark:text-slate-300 border border-slate-200/80 dark:border-slate-700 transition flex items-center gap-1.5 cursor-pointer';
    });
    document.getElementById('tab-' + gameKey).className = 'arcade-tab px-4 py-2 rounded-xl text-xs font-extrabold bg-[#6558f5] text-white shadow-sm transition flex items-center gap-1.5 cursor-pointer';
    document.getElementById('currentScoreDisplay').textContent = '0';
    renderLeaderboard(gameKey, INITIAL_LEADERBOARDS[gameKey] || []);
    if (gameKey === 'chess' && !chessState) initChessGame();
  }

  // ==================== 1. SNAKE NEON ====================
  const sCanvas = document.getElementById('snakeCanvas');
  const sCtx = sCanvas.getContext('2d');
  const GRID = 18, CELL = 20;
  let snake = [{ x: 8, y: 9 }, { x: 7, y: 9 }, { x: 6, y: 9 }, { x: 5, y: 9 }];
  let sDir = { x: 1, y: 0 }, nextDir = { x: 1, y: 0 }, sFood = { x: 13, y: 9 }, sScore = 0, sTimer = null;

  function drawRoundedRect(ctx, x, y, w, h, r) {
    ctx.beginPath();
    ctx.moveTo(x + r, y);
    ctx.arcTo(x + w, y, x + w, y + h, r);
    ctx.arcTo(x + w, y + h, x, y + h, r);
    ctx.arcTo(x, y + h, x, y, r);
    ctx.arcTo(x, y, x + w, y, r);
    ctx.closePath();
    ctx.fill();
  }

  function drawSnakeFrame(showOverlayText = '') {
    // Background + subtle grid
    sCtx.fillStyle = '#0f1221';
    sCtx.fillRect(0, 0, sCanvas.width, sCanvas.height);
    sCtx.strokeStyle = 'rgba(255, 255, 255, 0.04)';
    sCtx.lineWidth = 1;
    for (let i = 1; i < GRID; i++) {
      sCtx.beginPath();
      sCtx.moveTo(i * CELL, 0);
      sCtx.lineTo(i * CELL, sCanvas.height);
      sCtx.stroke();
      sCtx.beginPath();
      sCtx.moveTo(0, i * CELL);
      sCtx.lineTo(sCanvas.width, i * CELL);
      sCtx.stroke();
    }

    // Neon Food
    sCtx.save();
    sCtx.shadowColor = '#68cfa3';
    sCtx.shadowBlur = 14;
    sCtx.fillStyle = '#68cfa3';
    sCtx.beginPath();
    sCtx.arc(sFood.x * CELL + CELL / 2, sFood.y * CELL + CELL / 2, CELL / 2.6, 0, Math.PI * 2);
    sCtx.fill();
    sCtx.restore();

    // Neon Snake Body
    snake.forEach((seg, i) => {
      sCtx.save();
      if (i === 0) {
        sCtx.shadowColor = '#a5a1d4';
        sCtx.shadowBlur = 10;
        sCtx.fillStyle = '#a5a1d4';
      } else {
        const alpha = Math.max(0.45, 1 - (i / (snake.length + 6)));
        sCtx.fillStyle = `rgba(101, 88, 245, ${alpha})`;
      }
      drawRoundedRect(sCtx, seg.x * CELL + 2, seg.y * CELL + 2, CELL - 4, CELL - 4, i === 0 ? 6 : 5);
      sCtx.restore();

      // Eyes on head
      if (i === 0) {
        sCtx.fillStyle = '#0f1221';
        const cx = seg.x * CELL + CELL / 2;
        const cy = seg.y * CELL + CELL / 2;
        const ex1 = cx + (sDir.x * 3) + (sDir.y !== 0 ? -3.5 : 0);
        const ey1 = cy + (sDir.y * 3) + (sDir.x !== 0 ? -3.5 : 0);
        const ex2 = cx + (sDir.x * 3) + (sDir.y !== 0 ? 3.5 : 0);
        const ey2 = cy + (sDir.y * 3) + (sDir.x !== 0 ? 3.5 : 0);
        sCtx.beginPath(); sCtx.arc(ex1, ey1, 2, 0, Math.PI * 2); sCtx.fill();
        sCtx.beginPath(); sCtx.arc(ex2, ey2, 2, 0, Math.PI * 2); sCtx.fill();
      }
    });

    if (showOverlayText) {
      sCtx.fillStyle = 'rgba(15, 18, 33, 0.72)';
      sCtx.fillRect(0, 0, sCanvas.width, sCanvas.height);
      sCtx.fillStyle = '#ffffff';
      sCtx.font = '800 17px Plus Jakarta Sans, sans-serif';
      sCtx.textAlign = 'center';
      sCtx.fillText(showOverlayText, sCanvas.width / 2, sCanvas.height / 2 - 6);
      sCtx.fillStyle = '#a5a1d4';
      sCtx.font = '600 12px Plus Jakarta Sans, sans-serif';
      sCtx.fillText('Tekan Mulai atau tombol Spasi', sCanvas.width / 2, sCanvas.height / 2 + 18);
    }
  }

  function spawnSnakeFood() {
    let pt;
    do {
      pt = { x: Math.floor(Math.random() * GRID), y: Math.floor(Math.random() * GRID) };
    } while (snake.some(s => s.x === pt.x && s.y === pt.y));
    sFood = pt;
  }

  function startSnake() {
    if (sTimer) clearInterval(sTimer);
    snake = [{ x: 8, y: 9 }, { x: 7, y: 9 }, { x: 6, y: 9 }, { x: 5, y: 9 }];
    sDir = { x: 1, y: 0 };
    nextDir = { x: 1, y: 0 };
    sScore = 0;
    document.getElementById('currentScoreDisplay').textContent = '0';
    spawnSnakeFood();
    drawSnakeFrame();
    sTimer = setInterval(() => {
      sDir = nextDir;
      const head = { x: snake[0].x + sDir.x, y: snake[0].y + sDir.y };
      if (head.x < 0 || head.y < 0 || head.x >= GRID || head.y >= GRID || snake.some(s => s.x === head.x && s.y === head.y)) {
        clearInterval(sTimer);
        sTimer = null;
        if (sScore > 0) submitArcadeScore('snake', sScore);
        drawSnakeFrame('Game Over! Skor: ' + sScore);
        return;
      }
      snake.unshift(head);
      if (head.x === sFood.x && head.y === sFood.y) {
        sScore += 10;
        document.getElementById('currentScoreDisplay').textContent = String(sScore);
        spawnSnakeFood();
      } else {
        snake.pop();
      }
      drawSnakeFrame();
    }, 120);
  }

  function setSnakeDir(dx, dy) {
    if (sDir.x === -dx && sDir.y === -dy) return;
    nextDir = { x: dx, y: dy };
  }

  // ==================== 2. REACTION SPEED TEST ====================
  let reactState = 'idle', reactTimer = null, reactStart = 0;
  function handleReactionClick() {
    const pad = document.getElementById('reactionPad');
    const title = document.getElementById('reactionTitle');
    const sub = document.getElementById('reactionSub');
    if (reactState === 'idle' || reactState === 'done') {
      reactState = 'waiting';
      pad.className = 'w-full max-w-md h-64 rounded-3xl bg-amber-500 text-white flex flex-col items-center justify-center gap-2 p-6 text-center shadow-lg transition-colors cursor-pointer select-none';
      title.textContent = 'Tunggu Hijau...';
      sub.textContent = 'Jangan klik dulu sebelum berwarna hijau!';
      const delay = 1400 + Math.random() * 2500;
      reactTimer = setTimeout(() => {
        reactState = 'ready';
        reactStart = performance.now();
        pad.className = 'w-full max-w-md h-64 rounded-3xl bg-emerald-500 text-white flex flex-col items-center justify-center gap-2 p-6 text-center shadow-lg transition-colors cursor-pointer select-none';
        title.textContent = 'KLIK SEKARANG!';
        sub.textContent = 'Cepat!';
      }, delay);
    } else if (reactState === 'waiting') {
      clearTimeout(reactTimer);
      reactState = 'idle';
      pad.className = 'w-full max-w-md h-64 rounded-3xl bg-rose-500 text-white flex flex-col items-center justify-center gap-2 p-6 text-center shadow-lg transition-colors cursor-pointer select-none';
      title.textContent = 'Terlalu Cepat!';
      sub.textContent = 'Klik lagi untuk mengulang.';
    } else if (reactState === 'ready') {
      const ms = Math.round(performance.now() - reactStart);
      const score = Math.max(10, 1000 - ms);
      reactState = 'done';
      pad.className = 'w-full max-w-md h-64 rounded-3xl bg-[#6558f5] text-white flex flex-col items-center justify-center gap-2 p-6 text-center shadow-lg transition-colors cursor-pointer select-none';
      title.textContent = `${ms} ms (Skor: ${score})`;
      sub.textContent = 'Klik lagi untuk mencoba lebih cepat!';
      document.getElementById('currentScoreDisplay').textContent = String(score);
      submitArcadeScore('reaction', score);
    }
  }

  document.addEventListener('keydown', function(e) {
    if (['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight'].includes(e.key) && activeGame === 'snake') {
      const tag = (document.activeElement && document.activeElement.tagName) || '';
      if (tag !== 'INPUT' && tag !== 'TEXTAREA') e.preventDefault();
    }
    if (activeGame === 'snake') {
      if (e.key === ' ' && !sTimer) { e.preventDefault(); startSnake(); return; }
      if (e.key === 'ArrowUp' || e.key === 'w') setSnakeDir(0, -1);
      else if (e.key === 'ArrowDown' || e.key === 's') setSnakeDir(0, 1);
      else if (e.key === 'ArrowLeft' || e.key === 'a') setSnakeDir(-1, 0);
      else if (e.key === 'ArrowRight' || e.key === 'd') setSnakeDir(1, 0);
    }
  });

  // ==================== 4. AMBIENT SOUND (WEB AUDIO API) ====================
  let audioCtx = null, ambGain = null, ambSource = null, lofiTimer = null, currentAmbType = null;
  const AMB_IDLE_CLS = 'amb-btn px-2.5 py-2 rounded-xl bg-[#f7f7fb] dark:bg-[#151828] border border-slate-200/80 dark:border-slate-700 text-[11px] font-extrabold text-slate-600 dark:text-slate-300 hover:border-[#6558f5] transition cursor-pointer';
  const AMB_ACT_CLS  = 'amb-btn px-2.5 py-2 rounded-xl bg-[#6558f5] border border-[#6558f5] text-[11px] font-extrabold text-white shadow-sm transition cursor-pointer';

  function stopAmbient() {
    if (ambSource) { try { ambSource.stop(); } catch (e) {} ambSource = null; }
    if (lofiTimer) { clearInterval(lofiTimer); lofiTimer = null; }
    currentAmbType = null;
    const badge = document.getElementById('ambientStatusBadge');
    badge.textContent = 'OFF';
    badge.className = 'text-[10px] font-extrabold px-2.5 py-0.5 rounded-full bg-slate-100 dark:bg-slate-800 text-slate-500';
    document.querySelectorAll('.amb-btn').forEach(b => { b.className = AMB_IDLE_CLS; });
  }
  function playLofiChord(freqs, dest) {
    if (!audioCtx || currentAmbType !== 'lofi') return;
    const now = audioCtx.currentTime;
    const lp = audioCtx.createBiquadFilter();
    lp.type = 'lowpass';
    lp.frequency.setValueAtTime(1800, now);
    lp.connect(dest);

    freqs.forEach((f, idx) => {
      const osc = audioCtx.createOscillator();
      const g = audioCtx.createGain();
      osc.type = idx === 0 ? 'sine' : 'triangle';
      osc.frequency.setValueAtTime(f, now);
      osc.detune.setValueAtTime((idx % 2 === 0 ? 4 : -4), now);
      const peak = 0.55 / freqs.length;
      const sustain = 0.35 / freqs.length;
      g.gain.setValueAtTime(0.001, now);
      g.gain.linearRampToValueAtTime(peak, now + 0.25);
      g.gain.linearRampToValueAtTime(sustain, now + 1.4);
      g.gain.exponentialRampToValueAtTime(0.001, now + 3.1);
      osc.connect(g);
      g.connect(lp);
      osc.start(now);
      osc.stop(now + 3.15);
    });
  }
  function toggleAmbient(type, btn) {
    if (currentAmbType === type) { stopAmbient(); return; }
    stopAmbient();
    const AudioCtor = window.AudioContext || window.webkitAudioContext;
    if (!AudioCtor) return;
    if (!audioCtx) audioCtx = new AudioCtor();
    if (audioCtx.state === 'suspended') audioCtx.resume();

    ambGain = audioCtx.createGain();
    ambGain.gain.value = (parseInt(document.getElementById('ambientVolume').value, 10) / 100) * 0.65;
    ambGain.connect(audioCtx.destination);

    btn.className = AMB_ACT_CLS;
    const badge = document.getElementById('ambientStatusBadge');
    badge.textContent = 'PLAYING';
    badge.className = 'text-[10px] font-extrabold px-2.5 py-0.5 rounded-full bg-emerald-100 dark:bg-emerald-950/60 text-emerald-700 dark:text-emerald-300';

    if (type === 'lofi') {
      const bufSize = audioCtx.sampleRate * 4;
      const buffer = audioCtx.createBuffer(1, bufSize, audioCtx.sampleRate);
      const out = buffer.getChannelData(0);
      for (let i = 0; i < bufSize; i++) {
        out[i] = Math.random() < 0.0015 ? (Math.random() * 0.22 - 0.11) : (Math.random() * 0.01 - 0.005);
      }
      const vinyl = audioCtx.createBufferSource();
      vinyl.buffer = buffer;
      vinyl.loop = true;
      const lpV = audioCtx.createBiquadFilter();
      lpV.type = 'lowpass';
      lpV.frequency.value = 1200;
      vinyl.connect(lpV);
      lpV.connect(ambGain);
      vinyl.start();
      ambSource = vinyl;
      currentAmbType = 'lofi';

      const chords = [
        [174.61, 220.00, 261.63, 329.63],
        [164.81, 196.00, 246.94, 293.66],
        [146.83, 174.61, 220.00, 261.63],
        [130.81, 164.81, 196.00, 246.94]
      ];
      let step = 0;
      playLofiChord(chords[0], ambGain);
      lofiTimer = setInterval(() => {
        step = (step + 1) % chords.length;
        playLofiChord(chords[step], ambGain);
      }, 2400);
      return;
    }

    const bufSize = audioCtx.sampleRate * 4;
    const buffer = audioCtx.createBuffer(1, bufSize, audioCtx.sampleRate);
    const out = buffer.getChannelData(0);
    let lastOut = 0;
    for (let i = 0; i < bufSize; i++) {
      const white = Math.random() * 2 - 1;
      if (type === 'brown') {
        out[i] = (lastOut + (0.02 * white)) / 1.02;
        lastOut = out[i];
        out[i] *= 3.2;
      } else if (type === 'rain') {
        lastOut = 0.96 * lastOut + 0.04 * white;
        out[i] = lastOut * 2.4;
      } else {
        out[i] = white * 0.25;
      }
    }
    const src = audioCtx.createBufferSource();
    src.buffer = buffer;
    src.loop = true;

    const filter = audioCtx.createBiquadFilter();
    filter.type = 'lowpass';
    filter.frequency.value = type === 'rain' ? 1200 : (type === 'brown' ? 420 : 2800);

    src.connect(filter);
    filter.connect(ambGain);
    src.start();
    ambSource = src;
    currentAmbType = type;
  }
  function updateAmbientVolume(val) {
    if (ambGain) ambGain.gain.value = (parseInt(val, 10) / 100) * 0.65;
  }

  // ==================== 5. BREAK TIMER ====================
  let breakSec = 300, breakInt = null;
  function updateBreakUI() {
    const m = String(Math.floor(breakSec / 60)).padStart(2, '0');
    const s = String(breakSec % 60).padStart(2, '0');
    document.getElementById('breakTimerDisplay').textContent = `${m}:${s}`;
  }
  function setBreakMinutes(min) {
    if (breakInt) { clearInterval(breakInt); breakInt = null; document.getElementById('breakStartBtn').textContent = 'Mulai'; }
    breakSec = min * 60;
    updateBreakUI();
  }
  function toggleBreakTimer() {
    const btn = document.getElementById('breakStartBtn');
    if (breakInt) {
      clearInterval(breakInt);
      breakInt = null;
      btn.textContent = 'Mulai';
      return;
    }
    btn.textContent = 'Pause';
    breakInt = setInterval(() => {
      if (breakSec <= 0) {
        clearInterval(breakInt);
        breakInt = null;
        btn.textContent = 'Mulai';
        alert('Waktu istirahat selesai! Semangat lanjut bertugas.');
        return;
      }
      breakSec--;
      updateBreakUI();
    }, 1000);
  }

  // ==================== 6. CATUR PRO AI (FULL RULES + ALPHA-BETA MINIMAX) ====================
  let chessState = null, chessSelected = null, chessLegalForSel = [], chessUndoStack = [], chessPendingPromo = null, chessAiBusy = false;
  const CHESS_GLYPHS = {
    wp: '♙', wn: '♘', wb: '♗', wr: '♖', wq: '♕', wk: '♔',
    bp: '♟', bn: '♞', bb: '♝', br: '♜', bq: '♛', bk: '♚'
  };
  const PIECE_VAL = { p: 100, n: 320, b: 330, r: 500, q: 900, k: 20000 };
  const PST_P = [
    [0,0,0,0,0,0,0,0],[50,50,50,50,50,50,50,50],[10,10,20,30,30,20,10,10],[5,5,10,25,25,10,5,5],
    [0,0,0,20,20,0,0,0],[5,-5,-10,0,0,-10,-5,5],[5,10,10,-20,-20,10,10,5],[0,0,0,0,0,0,0,0]
  ];
  const PST_N = [
    [-50,-40,-30,-30,-30,-30,-40,-50],[-40,-20,0,0,0,0,-20,-40],[-30,0,10,15,15,10,0,-30],[-30,5,15,20,20,15,5,-30],
    [-30,0,15,20,20,15,0,-30],[-30,5,10,15,15,10,5,-30],[-40,-20,0,5,5,0,-20,-40],[-50,-40,-30,-30,-30,-30,-40,-50]
  ];
  const PST_B = [
    [-20,-10,-10,-10,-10,-10,-10,-20],[-10,0,0,0,0,0,0,-10],[-10,0,5,10,10,5,0,-10],[-10,5,5,10,10,5,5,-10],
    [-10,0,10,10,10,10,0,-10],[-10,10,10,10,10,10,10,-10],[-10,5,0,0,0,0,5,-10],[-20,-10,-10,-10,-10,-10,-10,-20]
  ];
  const PST_R = [
    [0,0,0,0,0,0,0,0],[5,10,10,10,10,10,10,5],[-5,0,0,0,0,0,0,-5],[-5,0,0,0,0,0,0,-5],
    [-5,0,0,0,0,0,0,-5],[-5,0,0,0,0,0,0,-5],[-5,0,0,0,0,0,0,-5],[0,0,0,5,5,0,0,0]
  ];
  const PST_Q = [
    [-20,-10,-10,-5,-5,-10,-10,-20],[-10,0,0,0,0,0,0,-10],[-10,0,5,5,5,5,0,-10],[-5,0,5,5,5,5,0,-5],
    [0,0,5,5,5,5,0,-5],[-10,5,5,5,5,5,0,-10],[-10,0,5,0,0,0,0,-10],[-20,-10,-10,-5,-5,-10,-10,-20]
  ];
  const PST_K = [
    [-30,-40,-40,-50,-50,-40,-40,-30],[-30,-40,-40,-50,-50,-40,-40,-30],[-30,-40,-40,-50,-50,-40,-40,-30],[-30,-40,-40,-50,-50,-40,-40,-30],
    [-20,-30,-30,-40,-40,-30,-30,-20],[-10,-20,-20,-20,-20,-20,-20,-10],[20,20,0,0,0,0,20,20],[20,30,10,0,0,10,30,20]
  ];
  const PST_MAP = { p: PST_P, n: PST_N, b: PST_B, r: PST_R, q: PST_Q, k: PST_K };

  function cloneState(st) {
    return {
      board: st.board.map(r => [...r]),
      turn: st.turn,
      castling: { ...st.castling },
      ep: st.ep ? { ...st.ep } : null,
      halfmove: st.halfmove,
      fullmove: st.fullmove,
      lastMove: st.lastMove ? { ...st.lastMove } : null,
      history: [...st.history],
      capW: [...st.capW],
      capB: [...st.capB],
      over: st.over,
      resultText: st.resultText
    };
  }

  function initChessGame() {
    const startBoard = [
      ['br','bn','bb','bq','bk','bb','bn','br'],
      ['bp','bp','bp','bp','bp','bp','bp','bp'],
      [null,null,null,null,null,null,null,null],
      [null,null,null,null,null,null,null,null],
      [null,null,null,null,null,null,null,null],
      [null,null,null,null,null,null,null,null],
      ['wp','wp','wp','wp','wp','wp','wp','wp'],
      ['wr','wn','wb','wq','wk','wb','wn','wr']
    ];
    chessState = {
      board: startBoard,
      turn: 'w',
      castling: { wK: true, wQ: true, bK: true, bQ: true },
      ep: null,
      halfmove: 0,
      fullmove: 1,
      lastMove: null,
      history: [],
      capW: [],
      capB: [],
      over: false,
      resultText: ''
    };
    chessSelected = null;
    chessLegalForSel = [];
    chessUndoStack = [];
    chessPendingPromo = null;
    chessAiBusy = false;
    document.getElementById('chessPromoModal').classList.add('hidden');
    renderChessBoard();
    const playerCol = document.getElementById('chessPlayerColor').value;
    if (playerCol === 'b') triggerAiChessMove();
  }

  function isSquareAttacked(board, tr, tc, byColor) {
    const pawnDir = byColor === 'w' ? 1 : -1;
    for (const dc of [-1, 1]) {
      const r = tr + pawnDir, c = tc + dc;
      if (r >= 0 && r < 8 && c >= 0 && c < 8 && board[r][c] === byColor + 'p') return true;
    }
    for (const [dr, dc] of [[-2,-1],[-2,1],[-1,-2],[-1,2],[1,-2],[1,2],[2,-1],[2,1]]) {
      const r = tr + dr, c = tc + dc;
      if (r >= 0 && r < 8 && c >= 0 && c < 8 && board[r][c] === byColor + 'n') return true;
    }
    for (let dr = -1; dr <= 1; dr++) for (let dc = -1; dc <= 1; dc++) {
      if (dr === 0 && dc === 0) continue;
      const r = tr + dr, c = tc + dc;
      if (r >= 0 && r < 8 && c >= 0 && c < 8 && board[r][c] === byColor + 'k') return true;
    }
    for (const [dr, dc] of [[-1,0],[1,0],[0,-1],[0,1]]) {
      let r = tr + dr, c = tc + dc;
      while (r >= 0 && r < 8 && c >= 0 && c < 8) {
        const p = board[r][c];
        if (p) { if (p === byColor + 'r' || p === byColor + 'q') return true; break; }
        r += dr; c += dc;
      }
    }
    for (const [dr, dc] of [[-1,-1],[-1,1],[1,-1],[1,1]]) {
      let r = tr + dr, c = tc + dc;
      while (r >= 0 && r < 8 && c >= 0 && c < 8) {
        const p = board[r][c];
        if (p) { if (p === byColor + 'b' || p === byColor + 'q') return true; break; }
        r += dr; c += dc;
      }
    }
    return false;
  }

  function findKing(board, color) {
    for (let r = 0; r < 8; r++) for (let c = 0; c < 8; c++) if (board[r][c] === color + 'k') return { r, c };
    return null;
  }

  function inCheck(board, color) {
    const k = findKing(board, color);
    if (!k) return false;
    return isSquareAttacked(board, k.r, k.c, color === 'w' ? 'b' : 'w');
  }

  function genPseudoMoves(st, color) {
    const b = st.board, moves = [], opp = color === 'w' ? 'b' : 'w';
    for (let r = 0; r < 8; r++) {
      for (let c = 0; c < 8; c++) {
        const p = b[r][c];
        if (!p || p[0] !== color) continue;
        const t = p[1];
        if (t === 'p') {
          const dir = color === 'w' ? -1 : 1, startR = color === 'w' ? 6 : 1, promoR = color === 'w' ? 0 : 7;
          if (r + dir >= 0 && r + dir < 8 && !b[r + dir][c]) {
            if (r + dir === promoR) ['q','r','b','n'].forEach(pr => moves.push({ fr:r, fc:c, tr:r+dir, tc:c, promo:pr }));
            else {
              moves.push({ fr:r, fc:c, tr:r+dir, tc:c });
              if (r === startR && !b[r + 2 * dir][c]) moves.push({ fr:r, fc:c, tr:r+2*dir, tc:c, doublePush:true });
            }
          }
          for (const dc of [-1, 1]) {
            const nr = r + dir, nc = c + dc;
            if (nr < 0 || nr >= 8 || nc < 0 || nc >= 8) continue;
            if (b[nr][nc] && b[nr][nc][0] === opp) {
              if (nr === promoR) ['q','r','b','n'].forEach(pr => moves.push({ fr:r, fc:c, tr:nr, tc:nc, cap:b[nr][nc], promo:pr }));
              else moves.push({ fr:r, fc:c, tr:nr, tc:nc, cap:b[nr][nc] });
            } else if (st.ep && st.ep.r === nr && st.ep.c === nc) {
              moves.push({ fr:r, fc:c, tr:nr, tc:nc, epCapture:true, cap: opp + 'p' });
            }
          }
        } else if (t === 'n') {
          for (const [dr, dc] of [[-2,-1],[-2,1],[-1,-2],[-1,2],[1,-2],[1,2],[2,-1],[2,1]]) {
            const nr = r + dr, nc = c + dc;
            if (nr >= 0 && nr < 8 && nc >= 0 && nc < 8 && (!b[nr][nc] || b[nr][nc][0] === opp)) {
              moves.push({ fr:r, fc:c, tr:nr, tc:nc, cap:b[nr][nc] || null });
            }
          }
        } else if (t === 'b' || t === 'r' || t === 'q') {
          const dirs = t === 'b' ? [[-1,-1],[-1,1],[1,-1],[1,1]] : (t === 'r' ? [[-1,0],[1,0],[0,-1],[0,1]] : [[-1,-1],[-1,1],[1,-1],[1,1],[-1,0],[1,0],[0,-1],[0,1]]);
          for (const [dr, dc] of dirs) {
            let nr = r + dr, nc = c + dc;
            while (nr >= 0 && nr < 8 && nc >= 0 && nc < 8) {
              if (!b[nr][nc]) moves.push({ fr:r, fc:c, tr:nr, tc:nc });
              else { if (b[nr][nc][0] === opp) moves.push({ fr:r, fc:c, tr:nr, tc:nc, cap:b[nr][nc] }); break; }
              nr += dr; nc += dc;
            }
          }
        } else if (t === 'k') {
          for (let dr = -1; dr <= 1; dr++) for (let dc = -1; dc <= 1; dc++) {
            if (dr === 0 && dc === 0) continue;
            const nr = r + dr, nc = c + dc;
            if (nr >= 0 && nr < 8 && nc >= 0 && nc < 8 && (!b[nr][nc] || b[nr][nc][0] === opp)) {
              moves.push({ fr:r, fc:c, tr:nr, tc:nc, cap:b[nr][nc] || null });
            }
          }
          // Castling
          const baseR = color === 'w' ? 7 : 0;
          if (r === baseR && c === 4 && !isSquareAttacked(b, baseR, 4, opp)) {
            if (st.castling[color + 'K'] && !b[baseR][5] && !b[baseR][6] && b[baseR][7] === color + 'r' &&
                !isSquareAttacked(b, baseR, 5, opp) && !isSquareAttacked(b, baseR, 6, opp)) {
              moves.push({ fr:baseR, fc:4, tr:baseR, tc:6, castle:'K' });
            }
            if (st.castling[color + 'Q'] && !b[baseR][3] && !b[baseR][2] && !b[baseR][1] && b[baseR][0] === color + 'r' &&
                !isSquareAttacked(b, baseR, 3, opp) && !isSquareAttacked(b, baseR, 2, opp)) {
              moves.push({ fr:baseR, fc:4, tr:baseR, tc:2, castle:'Q' });
            }
          }
        }
      }
    }
    return moves;
  }

  function applyMoveRaw(st, mv) {
    const nb = st.board.map(r => [...r]);
    const piece = nb[mv.fr][mv.fc];
    const color = piece[0], opp = color === 'w' ? 'b' : 'w';
    nb[mv.fr][mv.fc] = null;
    if (mv.epCapture) nb[mv.fr][mv.tc] = null;
    nb[mv.tr][mv.tc] = mv.promo ? (color + mv.promo) : piece;

    const nc = { ...st.castling };
    if (piece === 'wk') { nc.wK = false; nc.wQ = false; }
    if (piece === 'bk') { nc.bK = false; nc.bQ = false; }
    if (piece === 'wr' && mv.fr === 7 && mv.fc === 0) nc.wQ = false;
    if (piece === 'wr' && mv.fr === 7 && mv.fc === 7) nc.wK = false;
    if (piece === 'br' && mv.fr === 0 && mv.fc === 0) nc.bQ = false;
    if (piece === 'br' && mv.fr === 0 && mv.fc === 7) nc.bK = false;
    if (mv.tr === 7 && mv.tc === 0) nc.wQ = false;
    if (mv.tr === 7 && mv.tc === 7) nc.wK = false;
    if (mv.tr === 0 && mv.tc === 0) nc.bQ = false;
    if (mv.tr === 0 && mv.tc === 7) nc.bK = false;

    if (mv.castle === 'K') { nb[mv.tr][5] = nb[mv.tr][7]; nb[mv.tr][7] = null; }
    if (mv.castle === 'Q') { nb[mv.tr][3] = nb[mv.tr][0]; nb[mv.tr][0] = null; }

    return {
      board: nb,
      turn: opp,
      castling: nc,
      ep: mv.doublePush ? { r: (mv.fr + mv.tr) / 2, c: mv.fc } : null,
      halfmove: (piece[1] === 'p' || mv.cap) ? 0 : st.halfmove + 1,
      fullmove: color === 'b' ? st.fullmove + 1 : st.fullmove,
      lastMove: { fr: mv.fr, fc: mv.fc, tr: mv.tr, tc: mv.tc },
      history: st.history,
      capW: st.capW,
      capB: st.capB,
      over: false,
      resultText: ''
    };
  }

  function genLegalMoves(st, color = st.turn) {
    const pseudo = genPseudoMoves(st, color);
    const legal = [];
    for (const mv of pseudo) {
      const next = applyMoveRaw(st, mv);
      if (!inCheck(next.board, color)) legal.push(mv);
    }
    return legal;
  }

  function moveToAlgebraic(st, mv, nextLegalCount, isChk) {
    const files = 'abcdefgh';
    const piece = st.board[mv.fr][mv.fc];
    if (mv.castle === 'K') return 'O-O' + (isChk ? (nextLegalCount === 0 ? '#' : '+') : '');
    if (mv.castle === 'Q') return 'O-O-O' + (isChk ? (nextLegalCount === 0 ? '#' : '+') : '');
    let s = '';
    if (piece[1] !== 'p') s += piece[1].toUpperCase();
    else if (mv.cap) s += files[mv.fc];
    if (mv.cap) s += 'x';
    s += files[mv.tc] + (8 - mv.tr);
    if (mv.promo) s += '=' + mv.promo.toUpperCase();
    if (isChk) s += (nextLegalCount === 0 ? '#' : '+');
    return s;
  }

  function evaluateBoard(st) {
    let score = 0;
    for (let r = 0; r < 8; r++) {
      for (let c = 0; c < 8; c++) {
        const p = st.board[r][c];
        if (!p) continue;
        const col = p[0], t = p[1];
        const pstR = col === 'w' ? r : (7 - r);
        const val = PIECE_VAL[t] + (PST_MAP[t] ? PST_MAP[t][pstR][c] : 0);
        score += (col === 'w' ? val : -val);
      }
    }
    return score;
  }

  function orderMoves(moves) {
    return moves.sort((a, b) => {
      const sa = (a.cap ? PIECE_VAL[a.cap[1]] : 0) + (a.promo ? 800 : 0);
      const sb = (b.cap ? PIECE_VAL[b.cap[1]] : 0) + (b.promo ? 800 : 0);
      return sb - sa;
    });
  }

  function alphabeta(st, depth, alpha, beta, maximizing) {
    const moves = genLegalMoves(st, st.turn);
    if (moves.length === 0) {
      if (inCheck(st.board, st.turn)) return maximizing ? (-100000 - depth) : (100000 + depth);
      return 0;
    }
    if (depth === 0) return evaluateBoard(st);
    orderMoves(moves);
    if (maximizing) {
      let best = -Infinity;
      for (const mv of moves) {
        const val = alphabeta(applyMoveRaw(st, mv), depth - 1, alpha, beta, false);
        if (val > best) best = val;
        if (best > alpha) alpha = best;
        if (beta <= alpha) break;
      }
      return best;
    } else {
      let best = Infinity;
      for (const mv of moves) {
        const val = alphabeta(applyMoveRaw(st, mv), depth - 1, alpha, beta, true);
        if (val < best) best = val;
        if (best < beta) beta = best;
        if (beta <= alpha) break;
      }
      return best;
    }
  }

  function commitChessMove(mv, saveUndo = true) {
    if (saveUndo) chessUndoStack.push(cloneState(chessState));
    const prev = chessState;
    const next = applyMoveRaw(prev, mv);
    next.history = [...prev.history];
    next.capW = [...prev.capW];
    next.capB = [...prev.capB];
    if (mv.cap) {
      if (mv.cap[0] === 'b') next.capW.push(mv.cap);
      else next.capB.push(mv.cap);
    }
    const nextLegal = genLegalMoves(next, next.turn);
    const chk = inCheck(next.board, next.turn);
    next.history.push(moveToAlgebraic(prev, mv, nextLegal.length, chk));

    if (nextLegal.length === 0) {
      next.over = true;
      if (chk) {
        const winner = prev.turn === 'w' ? 'Putih' : 'Hitam';
        next.resultText = `Skakmat! ${winner} Menang!`;
        const playerCol = document.getElementById('chessPlayerColor').value;
        if (prev.turn === playerCol) {
          const diff = parseInt(document.getElementById('chessDifficulty').value, 10);
          const base = diff === 4 ? 700 : (diff === 3 ? 350 : 150);
          const bonus = Math.max(0, 200 - next.fullmove * 3);
          const total = base + bonus;
          document.getElementById('currentScoreDisplay').textContent = String(total);
          submitArcadeScore('chess', total);
        }
      } else {
        next.resultText = 'Remis (Stalemate)!';
      }
    } else if (next.halfmove >= 100) {
      next.over = true;
      next.resultText = 'Remis (Aturan 50 Langkah)!';
    }

    chessState = next;
    chessSelected = null;
    chessLegalForSel = [];
    renderChessBoard();

    const playerCol = document.getElementById('chessPlayerColor').value;
    if (!chessState.over && chessState.turn !== playerCol) {
      triggerAiChessMove();
    }
  }

  function triggerAiChessMove() {
    chessAiBusy = true;
    renderChessBoard();
    setTimeout(() => {
      if (!chessState || chessState.over) { chessAiBusy = false; return; }
      const depth = parseInt(document.getElementById('chessDifficulty').value, 10) || 3;
      const moves = orderMoves(genLegalMoves(chessState, chessState.turn));
      if (moves.length === 0) { chessAiBusy = false; renderChessBoard(); return; }
      const maximizing = (chessState.turn === 'w');
      let bestMove = moves[0], bestVal = maximizing ? -Infinity : Infinity;
      for (const mv of moves) {
        const val = alphabeta(applyMoveRaw(chessState, mv), depth - 1, -Infinity, Infinity, !maximizing);
        if (maximizing ? (val > bestVal) : (val < bestVal)) {
          bestVal = val;
          bestMove = mv;
        }
      }
      chessAiBusy = false;
      commitChessMove(bestMove, false);
    }, 35);
  }

  function undoChessMove() {
    if (chessAiBusy || chessUndoStack.length === 0) return;
    chessState = chessUndoStack.pop();
    chessSelected = null;
    chessLegalForSel = [];
    renderChessBoard();
  }

  function onChessSquareClick(r, c) {
    if (!chessState || chessState.over || chessAiBusy) return;
    const playerCol = document.getElementById('chessPlayerColor').value;
    if (chessState.turn !== playerCol) return;

    const matching = chessLegalForSel.filter(m => m.tr === r && m.tc === c);
    if (matching.length > 0) {
      if (matching.some(m => m.promo)) {
        chessPendingPromo = { fr: matching[0].fr, fc: matching[0].fc, tr: r, tc: c, cap: matching[0].cap };
        document.getElementById('chessPromoModal').classList.remove('hidden');
        return;
      }
      commitChessMove(matching[0], true);
      return;
    }

    const p = chessState.board[r][c];
    if (p && p[0] === playerCol) {
      chessSelected = { r, c };
      chessLegalForSel = genLegalMoves(chessState, playerCol).filter(m => m.fr === r && m.fc === c);
    } else {
      chessSelected = null;
      chessLegalForSel = [];
    }
    renderChessBoard();
  }

  function finishPromotion(promoPiece) {
    document.getElementById('chessPromoModal').classList.add('hidden');
    if (!chessPendingPromo) return;
    const mv = { ...chessPendingPromo, promo: promoPiece };
    chessPendingPromo = null;
    commitChessMove(mv, true);
  }

  function renderChessBoard() {
    if (!chessState) return;
    const boardEl = document.getElementById('chessBoard');
    const playerCol = document.getElementById('chessPlayerColor').value;
    const flipped = (playerCol === 'b');
    const chk = inCheck(chessState.board, chessState.turn);
    const kingSq = chk ? findKing(chessState.board, chessState.turn) : null;

    let html = '';
    for (let i = 0; i < 64; i++) {
      const vr = Math.floor(i / 8), vc = i % 8;
      const r = flipped ? (7 - vr) : vr;
      const c = flipped ? (7 - vc) : vc;
      const isLight = (r + c) % 2 === 0;
      const p = chessState.board[r][c];
      const isSel = chessSelected && chessSelected.r === r && chessSelected.c === c;
      const isLast = chessState.lastMove && ((chessState.lastMove.fr === r && chessState.lastMove.fc === c) || (chessState.lastMove.tr === r && chessState.lastMove.tc === c));
      const isTarget = chessLegalForSel.some(m => m.tr === r && m.tc === c);
      const isKingChk = kingSq && kingSq.r === r && kingSq.c === c;

      let bg = isLight ? 'bg-[#ede9fe] dark:bg-[#3b3f5c]' : 'bg-[#6558f5]/80 dark:bg-[#23263d]';
      if (isLast) bg = isLight ? 'bg-amber-200 dark:bg-amber-700/60' : 'bg-amber-400/70 dark:bg-amber-800/70';
      if (isSel) bg = 'bg-emerald-400/80 dark:bg-emerald-600/80';
      if (isKingChk) bg = 'bg-rose-500';

      const pieceColorCls = p ? (p[0] === 'w' ? 'text-white drop-shadow-[0_1px_2px_rgba(0,0,0,0.85)]' : 'text-[#111827] drop-shadow-[0_1px_1px_rgba(255,255,255,0.45)]') : '';
      const dot = isTarget ? (p ? '<span class="absolute inset-1 rounded-full border-2 border-emerald-400 pointer-events-none"></span>' : '<span class="w-3 h-3 rounded-full bg-emerald-400/80 pointer-events-none"></span>') : '';

      html += `<button type="button" onclick="onChessSquareClick(${r},${c})" class="relative flex items-center justify-center text-2xl sm:text-3xl leading-none cursor-pointer ${bg} hover:brightness-105 transition-all">${dot}${p ? `<span class="${pieceColorCls}">${CHESS_GLYPHS[p]}</span>` : ''}</button>`;
    }
    boardEl.innerHTML = html;

    // Status bar
    const stText = document.getElementById('chessStatusText');
    const stTurn = document.getElementById('chessTurnBadge');
    stTurn.textContent = `Langkah #${chessState.fullmove}`;
    if (chessState.over) {
      stText.textContent = chessState.resultText;
    } else if (chessAiBusy) {
      stText.textContent = 'AI sedang berpikir...';
    } else {
      const turnLabel = chessState.turn === 'w' ? 'Putih' : 'Hitam';
      stText.textContent = (chessState.turn === playerCol ? `Giliran Anda (${turnLabel})` : `Giliran AI (${turnLabel})`) + (chk ? ' — SKAK!' : '');
    }

    // Captured & material
    document.getElementById('chessCapWhite').textContent = chessState.capW.length ? chessState.capW.map(p => CHESS_GLYPHS[p]).join(' ') : '—';
    document.getElementById('chessCapBlack').textContent = chessState.capB.length ? chessState.capB.map(p => CHESS_GLYPHS[p]).join(' ') : '—';
    const matW = chessState.capW.reduce((s, p) => s + PIECE_VAL[p[1]], 0);
    const matB = chessState.capB.reduce((s, p) => s + PIECE_VAL[p[1]], 0);
    const diffP = Math.round((matW - matB) / 100);
    document.getElementById('chessMatAdv').textContent = diffP > 0 ? `+${diffP} Putih` : (diffP < 0 ? `+${Math.abs(diffP)} Hitam` : 'Seimbang');

    // Move history
    const histEl = document.getElementById('chessMoveHistory');
    if (chessState.history.length === 0) {
      histEl.innerHTML = '<p class="text-slate-400 italic">Belum ada langkah.</p>';
    } else {
      let rows = [];
      for (let i = 0; i < chessState.history.length; i += 2) {
        const num = Math.floor(i / 2) + 1;
        const m1 = chessState.history[i];
        const m2 = chessState.history[i + 1] || '';
        rows.push(`<div class="grid grid-cols-12 gap-1"><span class="col-span-2 text-slate-400">${num}.</span><span class="col-span-5 font-bold">${m1}</span><span class="col-span-5 font-bold">${m2}</span></div>`);
      }
      histEl.innerHTML = rows.join('');
      histEl.scrollTop = histEl.scrollHeight;
    }
  }

  // Initial render
  drawSnakeFrame('Snake Neon Siap!');
  renderLeaderboard('snake', INITIAL_LEADERBOARDS.snake || []);
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
