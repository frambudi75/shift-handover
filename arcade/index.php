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
$allowedGames = ['snake', 'g2048', 'reaction'];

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
          <button type="button" onclick="switchArcadeGame('g2048')" id="tab-g2048"
                  class="arcade-tab px-4 py-2 rounded-xl text-xs font-extrabold bg-[#f7f7fb] dark:bg-[#151828] text-slate-600 dark:text-slate-300 border border-slate-200/80 dark:border-slate-700 transition flex items-center gap-1.5 cursor-pointer">
            <i class="ph-bold ph-grid-four"></i>
            <span>2048</span>
          </button>
          <button type="button" onclick="switchArcadeGame('reaction')" id="tab-reaction"
                  class="arcade-tab px-4 py-2 rounded-xl text-xs font-extrabold bg-[#f7f7fb] dark:bg-[#151828] text-slate-600 dark:text-slate-300 border border-slate-200/80 dark:border-slate-700 transition flex items-center gap-1.5 cursor-pointer">
            <i class="ph-bold ph-lightning"></i>
            <span>Tes Fokus</span>
          </button>
        </div>

        <div class="flex items-center gap-3 text-xs font-extrabold">
          <span class="text-slate-400">Skor: <strong id="currentScoreDisplay" class="text-[#6558f5] text-sm">0</strong></span>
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

      <!-- 2. 2048 -->
      <div id="panel-g2048" class="arcade-panel hidden flex flex-col items-center gap-4">
        <div id="grid2048" class="grid grid-cols-4 gap-2.5 p-3 rounded-2xl bg-slate-200 dark:bg-[#131522] w-[300px] sm:w-[340px]"></div>
        <div class="flex flex-wrap items-center justify-center gap-2">
          <button type="button" onclick="init2048()"
                  class="px-5 py-2 rounded-xl bg-[#6558f5] hover:bg-[#5244e8] text-white text-xs font-extrabold shadow-sm transition cursor-pointer">
            Game Baru 2048
          </button>
          <span class="text-[11px] text-slate-400">Gunakan Panah / WASD atau tombol arah</span>
        </div>
        <div class="grid grid-cols-3 gap-1.5 w-36 sm:hidden">
          <div></div>
          <button type="button" onclick="move2048('up')" class="p-3 rounded-xl bg-slate-100 dark:bg-slate-800 flex justify-center"><i class="ph-bold ph-arrow-up"></i></button>
          <div></div>
          <button type="button" onclick="move2048('left')" class="p-3 rounded-xl bg-slate-100 dark:bg-slate-800 flex justify-center"><i class="ph-bold ph-arrow-left"></i></button>
          <button type="button" onclick="move2048('down')" class="p-3 rounded-xl bg-slate-100 dark:bg-slate-800 flex justify-center"><i class="ph-bold ph-arrow-down"></i></button>
          <button type="button" onclick="move2048('right')" class="p-3 rounded-xl bg-slate-100 dark:bg-slate-800 flex justify-center"><i class="ph-bold ph-arrow-right"></i></button>
        </div>
      </div>

      <!-- 3. REACTION SPEED TEST -->
      <div id="panel-reaction" class="arcade-panel hidden flex flex-col items-center gap-4">
        <button type="button" id="reactionPad" onclick="handleReactionClick()"
                class="w-full max-w-md h-64 rounded-3xl bg-[#6558f5] text-white flex flex-col items-center justify-center gap-2 p-6 text-center shadow-lg transition-colors cursor-pointer select-none">
          <i class="ph-fill ph-lightning text-4xl"></i>
          <span id="reactionTitle" class="text-lg font-extrabold">Klik untuk Mulai Tes Fokus</span>
          <span id="reactionSub" class="text-xs text-white/80">Tunggu warna berubah menjadi HIJAU, lalu klik secepat mungkin!</span>
        </button>
        <p class="text-[11px] text-slate-400">Skor Fokus = 1000 - waktu reaksi (ms). Makin cepat reaksi, makin tinggi skor!</p>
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

        <div class="grid grid-cols-3 gap-2">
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
          <button type="button" onclick="setBreakMinutes(5)" class="flex-1 py-1.5 rounded-xl bg-[#f7f7fb] dark:bg-[#151828] text-[11px] font-bold hover:bg-indigo-50 cursor-pointer">5m</button>
          <button type="button" onclick="setBreakMinutes(10)" class="flex-1 py-1.5 rounded-xl bg-[#f7f7fb] dark:bg-[#151828] text-[11px] font-bold hover:bg-indigo-50 cursor-pointer">10m</button>
          <button type="button" onclick="setBreakMinutes(15)" class="flex-1 py-1.5 rounded-xl bg-[#f7f7fb] dark:bg-[#151828] text-[11px] font-bold hover:bg-indigo-50 cursor-pointer">15m</button>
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
          <span id="lbGameBadge" class="text-[10px] font-extrabold uppercase px-2.5 py-0.5 rounded-full bg-[#efeffb] dark:bg-indigo-950/60 text-[#6558f5]">Snake Neon</span>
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
    const labels = { snake: 'Snake Neon', g2048: '2048', reaction: 'Tes Fokus' };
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
          <span class="font-mono font-black text-[#6558f5] shrink-0">${parseInt(r.score, 10).toLocaleString('id-ID')}</span>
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
    if (gameKey === 'g2048' && board2048.length === 0) init2048();
  }

  // ==================== 1. SNAKE NEON ====================
  const sCanvas = document.getElementById('snakeCanvas');
  const sCtx = sCanvas.getContext('2d');
  const GRID = 18, CELL = 20;
  let snake = [], sDir = { x: 1, y: 0 }, nextDir = { x: 1, y: 0 }, sFood = { x: 10, y: 10 }, sScore = 0, sTimer = null;

  function drawSnakeFrame() {
    sCtx.fillStyle = '#131522';
    sCtx.fillRect(0, 0, sCanvas.width, sCanvas.height);
    // Food
    sCtx.fillStyle = '#68cfa3';
    sCtx.beginPath();
    sCtx.arc(sFood.x * CELL + CELL / 2, sFood.y * CELL + CELL / 2, CELL / 2.4, 0, Math.PI * 2);
    sCtx.fill();
    // Snake
    snake.forEach((seg, i) => {
      sCtx.fillStyle = i === 0 ? '#a5a1d4' : '#6558f5';
      sCtx.fillRect(seg.x * CELL + 2, seg.y * CELL + 2, CELL - 4, CELL - 4);
    });
  }

  function startSnake() {
    if (sTimer) clearInterval(sTimer);
    snake = [{ x: 8, y: 9 }, { x: 7, y: 9 }, { x: 6, y: 9 }];
    sDir = { x: 1, y: 0 };
    nextDir = { x: 1, y: 0 };
    sScore = 0;
    document.getElementById('currentScoreDisplay').textContent = '0';
    sFood = { x: Math.floor(Math.random() * GRID), y: Math.floor(Math.random() * GRID) };
    drawSnakeFrame();
    sTimer = setInterval(() => {
      sDir = nextDir;
      const head = { x: snake[0].x + sDir.x, y: snake[0].y + sDir.y };
      if (head.x < 0 || head.y < 0 || head.x >= GRID || head.y >= GRID || snake.some(s => s.x === head.x && s.y === head.y)) {
        clearInterval(sTimer);
        sTimer = null;
        if (sScore > 0) submitArcadeScore('snake', sScore);
        sCtx.fillStyle = 'rgba(19,21,34,0.75)';
        sCtx.fillRect(0, 0, sCanvas.width, sCanvas.height);
        sCtx.fillStyle = '#fff';
        sCtx.font = 'bold 18px sans-serif';
        sCtx.textAlign = 'center';
        sCtx.fillText('Game Over! Skor: ' + sScore, sCanvas.width / 2, sCanvas.height / 2);
        return;
      }
      snake.unshift(head);
      if (head.x === sFood.x && head.y === sFood.y) {
        sScore += 10;
        document.getElementById('currentScoreDisplay').textContent = String(sScore);
        sFood = { x: Math.floor(Math.random() * GRID), y: Math.floor(Math.random() * GRID) };
      } else {
        snake.pop();
      }
      drawSnakeFrame();
    }, 125);
  }

  function setSnakeDir(dx, dy) {
    if (sDir.x === -dx && sDir.y === -dy) return;
    nextDir = { x: dx, y: dy };
  }

  // ==================== 2. 2048 ====================
  let board2048 = [], score2048 = 0;
  function init2048() {
    board2048 = Array.from({ length: 4 }, () => [0, 0, 0, 0]);
    score2048 = 0;
    addTile2048();
    addTile2048();
    render2048();
  }
  function addTile2048() {
    const empty = [];
    for (let r = 0; r < 4; r++) for (let c = 0; c < 4; c++) if (board2048[r][c] === 0) empty.push([r, c]);
    if (empty.length === 0) return;
    const [r, c] = empty[Math.floor(Math.random() * empty.length)];
    board2048[r][c] = Math.random() < 0.9 ? 2 : 4;
  }
  function slideRow(row) {
    let arr = row.filter(v => v !== 0);
    for (let i = 0; i < arr.length - 1; i++) {
      if (arr[i] === arr[i + 1]) {
        arr[i] *= 2;
        score2048 += arr[i];
        arr[i + 1] = 0;
      }
    }
    arr = arr.filter(v => v !== 0);
    while (arr.length < 4) arr.push(0);
    return arr;
  }
  function move2048(dir) {
    const prev = JSON.stringify(board2048);
    if (dir === 'left') {
      board2048 = board2048.map(slideRow);
    } else if (dir === 'right') {
      board2048 = board2048.map(r => slideRow([...r].reverse()).reverse());
    } else if (dir === 'up' || dir === 'down') {
      for (let c = 0; c < 4; c++) {
        let col = [board2048[0][c], board2048[1][c], board2048[2][c], board2048[3][c]];
        if (dir === 'down') col.reverse();
        col = slideRow(col);
        if (dir === 'down') col.reverse();
        for (let r = 0; r < 4; r++) board2048[r][c] = col[r];
      }
    }
    if (JSON.stringify(board2048) !== prev) {
      addTile2048();
      render2048();
      document.getElementById('currentScoreDisplay').textContent = String(score2048);
      if (!canMove2048() && score2048 > 0) {
        submitArcadeScore('g2048', score2048);
      }
    }
  }
  function canMove2048() {
    for (let r = 0; r < 4; r++) for (let c = 0; c < 4; c++) {
      if (board2048[r][c] === 0) return true;
      if (r < 3 && board2048[r][c] === board2048[r + 1][c]) return true;
      if (c < 3 && board2048[r][c] === board2048[r][c + 1]) return true;
    }
    return false;
  }
  function render2048() {
    const el = document.getElementById('grid2048');
    const colors = {
      0: 'bg-slate-300/60 dark:bg-slate-800 text-transparent',
      2: 'bg-white text-slate-800', 4: 'bg-indigo-50 text-slate-800',
      8: 'bg-indigo-200 text-indigo-950', 16: 'bg-[#a5a1d4] text-white',
      32: 'bg-[#6558f5] text-white', 64: 'bg-purple-600 text-white',
      128: 'bg-emerald-500 text-white', 256: 'bg-amber-500 text-white',
      512: 'bg-rose-500 text-white', 1024: 'bg-pink-600 text-white', 2048: 'bg-yellow-400 text-slate-900'
    };
    el.innerHTML = board2048.flat().map(v => {
      const cls = colors[v] || 'bg-slate-900 text-white';
      return `<div class="h-16 rounded-xl flex items-center justify-center font-black text-lg shadow-2xs ${cls}">${v || ''}</div>`;
    }).join('');
    document.getElementById('currentScoreDisplay').textContent = String(score2048);
  }

  // ==================== 3. REACTION SPEED TEST ====================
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
    if (['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight'].includes(e.key) && (activeGame === 'snake' || activeGame === 'g2048')) {
      const tag = (document.activeElement && document.activeElement.tagName) || '';
      if (tag !== 'INPUT' && tag !== 'TEXTAREA') e.preventDefault();
    }
    if (activeGame === 'snake') {
      if (e.key === 'ArrowUp' || e.key === 'w') setSnakeDir(0, -1);
      else if (e.key === 'ArrowDown' || e.key === 's') setSnakeDir(0, 1);
      else if (e.key === 'ArrowLeft' || e.key === 'a') setSnakeDir(-1, 0);
      else if (e.key === 'ArrowRight' || e.key === 'd') setSnakeDir(1, 0);
    } else if (activeGame === 'g2048') {
      if (e.key === 'ArrowUp' || e.key === 'w') move2048('up');
      else if (e.key === 'ArrowDown' || e.key === 's') move2048('down');
      else if (e.key === 'ArrowLeft' || e.key === 'a') move2048('left');
      else if (e.key === 'ArrowRight' || e.key === 'd') move2048('right');
    }
  });

  // ==================== 4. AMBIENT SOUND (WEB AUDIO API) ====================
  let audioCtx = null, ambGain = null, ambSource = null, currentAmbType = null;
  function stopAmbient() {
    if (ambSource) { try { ambSource.stop(); } catch (e) {} ambSource = null; }
    currentAmbType = null;
    document.getElementById('ambientStatusBadge').textContent = 'OFF';
    document.querySelectorAll('.amb-btn').forEach(b => b.classList.remove('bg-[#6558f5]', 'text-white'));
  }
  function toggleAmbient(type, btn) {
    if (currentAmbType === type) { stopAmbient(); return; }
    stopAmbient();
    const AudioCtor = window.AudioContext || window.webkitAudioContext;
    if (!AudioCtor) return;
    if (!audioCtx) audioCtx = new AudioCtor();
    if (audioCtx.state === 'suspended') audioCtx.resume();

    const bufSize = audioCtx.sampleRate * 2;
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

    ambGain = audioCtx.createGain();
    ambGain.gain.value = (parseInt(document.getElementById('ambientVolume').value, 10) / 100) * 0.4;

    src.connect(filter);
    filter.connect(ambGain);
    ambGain.connect(audioCtx.destination);
    src.start();
    ambSource = src;
    currentAmbType = type;

    btn.classList.add('bg-[#6558f5]', 'text-white');
    document.getElementById('ambientStatusBadge').textContent = 'PLAYING';
  }
  function updateAmbientVolume(val) {
    if (ambGain) ambGain.gain.value = (parseInt(val, 10) / 100) * 0.4;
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

  // Initial render
  drawSnakeFrame();
  renderLeaderboard('snake', INITIAL_LEADERBOARDS.snake || []);
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
