<?php

/**
 * station_form.php : 대여소 등록·수정·삭제 (INSERT, UPDATE, DELETE)
 * 작성자 : 정하윤 (3. CRUD 웹)
 *
 * - 사용자 입력이 들어가는 쿼리는 전부 Prepared Statement 사용
 * - 처리 후 결과 메시지는 세션에 담고 같은 페이지로 redirect (새로고침 시 중복 처리 방지)
 * - 이용 기록(rental_daily)이 있는 대여소는 FK 때문에 삭제 불가 → 안내 메시지
 *
 */

$page_title = '대여소 관리';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/header.php';

// 작성자: 정하윤 — 화면 출력용 이스케이프 (index.php의 idx_h()처럼 접두어로 구분)
function sf_h($s)
{
  return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

// 작성자: 정하윤 — 결과 메시지를 세션에 저장하고 같은 페이지로 이동
function sf_redirect($type, $msg)
{
  $_SESSION['sf_flash'] = ['type' => $type, 'msg' => $msg];
  header('Location: station_form.php');
  exit;
}

$is_admin = ($_SESSION['role'] ?? '') === 'admin';

// ---------------------------------------------------------------------
// 1) POST 처리 (INSERT / UPDATE / DELETE)
// ---------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!$is_admin) {
    sf_redirect('error', '관리자만 수정할 수 있어요.');
  }

  $action = $_POST['action'] ?? '';

  try {
    if ($action === 'insert') {
      // 작성자: 정하윤 — 대여소 등록 (INSERT)
      $stmt = $conn->prepare(
        "INSERT INTO station (station_id, station_name, district_id, rack_count, status)
                 VALUES (?, ?, ?, ?, ?)"
      );
      $stmt->bind_param(
        'isiis',
        $_POST['station_id'],
        $_POST['station_name'],
        $_POST['district_id'],
        $_POST['rack_count'],
        $_POST['status']
      );
      $stmt->execute();
      $stmt->close();
      sf_redirect('ok', '대여소를 등록했어요.');
    } elseif ($action === 'update') {
      // 작성자: 정하윤 — 대여소 수정 (UPDATE)
      $stmt = $conn->prepare(
        "UPDATE station
                    SET station_name = ?, district_id = ?, rack_count = ?, status = ?
                  WHERE station_id = ?"
      );
      $stmt->bind_param(
        'siisi',
        $_POST['station_name'],
        $_POST['district_id'],
        $_POST['rack_count'],
        $_POST['status'],
        $_POST['station_id']
      );
      $stmt->execute();
      $stmt->close();
      sf_redirect('ok', '대여소 정보를 수정했어요.');
    } elseif ($action === 'delete') {
      // 작성자: 정하윤 — 대여소 삭제 (DELETE)
      $stmt = $conn->prepare("DELETE FROM station WHERE station_id = ?");
      $stmt->bind_param('i', $_POST['station_id']);
      $stmt->execute();
      $stmt->close();
      sf_redirect('ok', '대여소를 삭제했어요.');
    }
  } catch (mysqli_sql_exception $e) {
    // 1451: 자식 테이블(rental_daily, fault_report)이 참조 중이라 삭제 불가
    // 1062: 이미 있는 대여소 번호로 등록 시도
    if ($e->getCode() == 1451) {
      sf_redirect('error', '이용 기록이나 고장 신고가 있는 대여소는 삭제할 수 없어요. 대신 상태를 바꿔 주세요.');
    } elseif ($e->getCode() == 1062) {
      sf_redirect('error', '이미 있는 대여소 번호예요.');
    }
    sf_redirect('error', '처리 중 오류가 났어요: ' . $e->getMessage());
  }
}

// ---------------------------------------------------------------------
// 2) 결과 메시지 (한 번 보여주고 삭제)
// ---------------------------------------------------------------------
$flash = $_SESSION['sf_flash'] ?? null;
unset($_SESSION['sf_flash']);

// ---------------------------------------------------------------------
// 3) 수정 모드: ?edit=번호 로 들어오면 기존 값 불러오기 (SELECT)
// ---------------------------------------------------------------------
$edit = null;
if (isset($_GET['edit'])) {
  $stmt = $conn->prepare(
    "SELECT station_id, station_name, district_id, rack_count, status
           FROM station WHERE station_id = ?"
  );
  $edit_id = (int)$_GET['edit'];
  $stmt->bind_param('i', $edit_id);
  $stmt->execute();
  $edit = $stmt->get_result()->fetch_assoc();
  $stmt->close();
}

// ---------------------------------------------------------------------
// 4) 폼에 쓸 자치구 목록, 아래 표에 쓸 대여소 목록 (입력 없는 고정 조회)
// ---------------------------------------------------------------------
$districts = $conn->query(
  "SELECT district_id, district_name FROM district ORDER BY district_name"
)
  ->fetch_all(MYSQLI_ASSOC);

// 작성자: 정하윤 — 목록 검색 (이름·번호, 자치구 여러 개, 상태) : 모두 Prepared Statement 로 바인딩
$q = trim((string)($_GET['q'] ?? ''));
$f_districts = [];
foreach ((array)($_GET['district_ids'] ?? []) as $v) {
  if (ctype_digit((string)$v) && (int)$v > 0) {
    $f_districts[] = (int)$v;
  }
}
$f_districts = array_values(array_unique($f_districts));
$f_status = array_values(array_intersect(['정상', '점검중'], (array)($_GET['status'] ?? [])));

$where = [];
$types = '';
$params = [];
if ($q !== '') {
  $where[] = '(s.station_name LIKE ? OR CAST(s.station_id AS CHAR) = ?)';
  $types .= 'ss';
  $params[] = '%' . $q . '%';
  $params[] = $q;
}
if ($f_districts) {
  $where[] = 's.district_id IN (' . implode(',', array_fill(0, count($f_districts), '?')) . ')';
  $types .= str_repeat('i', count($f_districts));
  foreach ($f_districts as $id) {
    $params[] = $id;
  }
}
if ($f_status) {
  $where[] = 's.status IN (' . implode(',', array_fill(0, count($f_status), '?')) . ')';
  $types .= str_repeat('s', count($f_status));
  foreach ($f_status as $st) {
    $params[] = $st;
  }
}
$stmt = $conn->prepare(
  "SELECT s.station_id, s.station_name, s.district_id, d.district_name, s.rack_count, s.status, s.hangang_park
       FROM station s
       JOIN district d ON d.district_id = s.district_id"
    . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
    . ' ORDER BY s.station_id'
);
if ($types !== '') {
  $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$stations = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// 칩 옆 숫자 (전체 대여소 기준, 사용자 입력 없는 고정 조회)
$cnt_district = [];
$cnt_status = ['정상' => 0, '점검중' => 0];
foreach ($conn->query("SELECT district_id, status FROM station")->fetch_all(MYSQLI_ASSOC) as $r) {
  $cnt_district[(int)$r['district_id']] = ($cnt_district[(int)$r['district_id']] ?? 0) + 1;
  $cnt_status[$r['status']] = ($cnt_status[$r['status']] ?? 0) + 1;
}

$STATUS = ['정상', '점검중'];

// 작성자: 정하윤 — 화면용 값
$keep = array_filter(['q' => $q, 'district_ids' => $f_districts, 'status' => $f_status]);
$keep_qs = http_build_query($keep);
$district_name_by_id = array_column($districts, 'district_name', 'district_id');
$tags = [];
if ($q !== '') {
  $tags[] = ['"' . $q . '" 포함', 'green'];
}
if ($f_districts) {
  foreach ($f_districts as $id) {
    $tags[] = [$district_name_by_id[$id] ?? $id, 'green'];
  }
} else {
  $tags[] = ['자치구 전체', 'gray'];
}
$tags[] = $f_status ? [implode('·', $f_status), 'green'] : ['상태 전체', 'gray'];
$total_stations = array_sum($cnt_status);
?>
<main class="container">
  <div class="page-head">
    <div class="ph-text">
      <h2>대여소 관리</h2>
      <p class="lead"><?= $is_admin ? '대여소를 등록·수정·삭제합니다 · 관리자 전용' : '대여소 정보를 조회할 수 있어요 · 등록·수정·삭제는 관리자만 할 수 있어요' ?></p>
    </div>
    <?php if ($is_admin): ?>
      <span class="badge-pill"><?= ui_icon('lock', 13) ?>관리자 화면 · 등록·수정·삭제 가능</span>
      <a class="btn btn-primary"
        href="station_form.php<?= $keep_qs ? '?' . sf_h($keep_qs) : '' ?>#station-form"><?= ui_icon('plus', 18) ?>새 대여소
        등록</a>
    <?php else: ?>
      <span class="badge-pill gray"><?= ui_icon('lock', 13) ?>조회 전용</span>
    <?php endif; ?>
  </div>

  <?php if ($flash): ?>
    <?= ui_msg($flash['type'] === 'ok' ? 'success' : 'error', $flash['msg']) ?>
  <?php endif; ?>
  <?php if (!$is_admin): ?>
    <?= ui_msg('notice', '일반 사용자는 조회만 할 수 있어요. 고장이 보이면 각 행의 [고장 신고]로 바로 접수해 주세요.') ?>
  <?php endif; ?>

  <!-- 작성자: 정하윤 — 목록 검색 패널 -->
  <form method="get" action="station_form.php" class="search-panel">
    <label class="search-bar">
      <?= ui_icon('search', 20) ?>
      <input type="text" name="q" value="<?= sf_h($q) ?>" placeholder="대여소명 또는 번호로 검색" maxlength="50">
      <kbd>Enter</kbd>
    </label>
    <div class="filter-grid cols-2">
      <details class="filter-card" open>
        <summary>자치구<span class="fc-meta"><a href="station_form.php<?= $q !== '' ? '?q=' . urlencode($q) : '' ?>">선택
              해제</a></span></summary>
        <div class="fc-body">
          <div class="chips">
            <?php foreach ($districts as $d): $id = (int)$d['district_id']; ?>
              <?= ui_chip('checkbox', 'district_ids[]', $id, $d['district_name'], in_array($id, $f_districts, true), $cnt_district[$id] ?? 0) ?>
            <?php endforeach; ?>
          </div>
        </div>
      </details>
      <details class="filter-card" open>
        <summary>상태</summary>
        <div class="fc-body">
          <div class="chips">
            <?php foreach ($STATUS as $st): ?>
              <?= ui_chip('checkbox', 'status[]', $st, $st, in_array($st, $f_status, true), $cnt_status[$st] ?? 0) ?>
            <?php endforeach; ?>
          </div>
          <p class="fc-note">아무것도 안 고르면 전체 <?= $total_stations ?>개를 보여줘요</p>
        </div>
      </details>
    </div>
    <?= ui_action_bar($tags, 'station_form.php', '검색하기', count($stations) . '개') ?>
  </form>

  <div class="<?= $is_admin ? 'row-2 wide-left' : '' ?>">
    <!-- 대여소 목록 + 수정/삭제 버튼 -->
    <section class="panel">
      <div class="card-head">
        <div class="ch-text">
          <h3>대여소 목록<span class="accent"><?= count($stations) ?></span></h3>
          <p><?= $is_admin ? '[수정]을 누르면 오른쪽 폼에서 고칠 수 있어요' : sf_h(implode(' · ', array_column($tags, 0))) ?></p>
        </div>
      </div>
      <div class="table-wrap">
        <table class="result">
          <thead>
            <tr>
              <th>번호</th>
              <th>대여소명</th>
              <th>자치구</th>
              <th class="num">거치대</th>
              <th>상태</th>
              <th><?= $is_admin ? '관리' : '신고' ?></th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$stations): ?>
              <tr>
                <td colspan="6" class="empty">조건에 맞는 대여소가 없어요.</td>
              </tr>
            <?php endif; ?>
            <?php foreach ($stations as $s): ?>
              <tr class="<?= ($edit && (int)$edit['station_id'] === (int)$s['station_id']) ? 'is-selected' : '' ?>">
                <td class="muted"><?= (int)$s['station_id'] ?></td>
                <td><strong><?= sf_h($s['station_name']) ?></strong>
                  <?php if ($s['hangang_park'] !== null): ?><span
                      class="cell-sub"><?= ui_tag('한강 · ' . $s['hangang_park'], 'sky', false) ?></span><?php endif; ?></td>
                <td><?= sf_h($s['district_name']) ?></td>
                <td class="num"><strong><?= (int)$s['rack_count'] ?></strong> <small class="muted">대</small></td>
                <td><?= ui_tag($s['status'], ui_status_tone($s['status'])) ?></td>
                <td class="nowrap">
                  <?php if ($is_admin): ?>
                    <a class="btn btn-sm"
                      href="station_form.php?<?= sf_h(http_build_query($keep + ['edit' => (int)$s['station_id']])) ?>#station-form">수정</a>
                    <!-- 삭제 전 확인창 -->
                    <form method="post" class="inline-form"
                      onsubmit="return confirm('<?= sf_h($s['station_name']) ?> 대여소를 삭제할까요?');">
                      <input type="hidden" name="action" value="delete">
                      <input type="hidden" name="station_id" value="<?= (int)$s['station_id'] ?>">
                      <button type="submit" class="btn btn-sm btn-danger">삭제</button>
                    </form>
                  <?php else: ?>
                    <a class="btn btn-sm" href="report.php?station_id=<?= (int)$s['station_id'] ?>#report-form">고장 신고</a>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>

    <?php if ($is_admin): ?>
      <!-- 등록 / 수정 폼 (요구사항 2-(5): text, number, select, radio, button) -->
      <section class="panel" id="station-form">
        <div class="card-head">
          <div class="ch-text">
            <h3><?= $edit ? '대여소 수정' : '대여소 등록' ?></h3>
            <p><?= $edit ? (int)$edit['station_id'] . '번 · ' . sf_h($edit['station_name']) : '새 대여소 정보를 입력하세요' ?></p>
          </div>
          <?= $edit ? ui_tag('수정 중', 'orange') : ui_tag('새로 등록', 'green') ?>
        </div>
        <form method="post" class="form-stack">
          <input type="hidden" name="action" value="<?= $edit ? 'update' : 'insert' ?>">

          <label class="field"><span>대여소 번호</span>
            <input type="number" name="station_id" required value="<?= sf_h($edit['station_id'] ?? '') ?>"
              <?= $edit ? 'readonly' : '' ?>>
            <?php if ($edit): ?><small class="hint">번호는 기본키라 수정할 수 없어요</small><?php endif; ?>
          </label>

          <label class="field"><span>대여소명</span>
            <input type="text" name="station_name" required maxlength="100"
              value="<?= sf_h($edit['station_name'] ?? '') ?>">
          </label>

          <div class="field-row">
            <label class="field"><span>자치구</span>
              <select name="district_id" required>
                <?php foreach ($districts as $d): ?>
                  <option value="<?= (int)$d['district_id'] ?>"
                    <?= ($edit && $edit['district_id'] == $d['district_id']) ? 'selected' : '' ?>>
                    <?= sf_h($d['district_name']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </label>
            <label class="field" style="flex:0 0 120px"><span>거치대 수</span>
              <input type="number" name="rack_count" min="1" max="100" required
                value="<?= sf_h($edit['rack_count'] ?? '') ?>">
            </label>
          </div>

          <div class="field"><span>상태</span>
            <?= ui_segment('status', array_combine($STATUS, $STATUS), $edit['status'] ?? '정상') ?>
          </div>

          <div class="field-row" style="align-items:center">
            <?php if ($edit): ?><a class="btn btn-ghost"
                href="station_form.php<?= $keep_qs ? '?' . sf_h($keep_qs) : '' ?>">취소</a><?php endif; ?>
            <button type="submit" class="btn btn-primary" style="flex:1"><?= $edit ? '수정 저장' : '등록' ?></button>
          </div>
        </form>

        <?php if ($edit): ?>
          <div class="danger-zone" style="margin-top:16px">
            <form method="post" class="dz-head"
              onsubmit="return confirm('<?= sf_h($edit['station_name']) ?> 대여소를 삭제할까요?');">
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="station_id" value="<?= (int)$edit['station_id'] ?>">
              <strong>대여소 삭제</strong>
              <button type="submit" class="btn btn-sm btn-danger">삭제</button>
            </form>
            <p>이용 기록이나 고장 신고가 있으면 삭제되지 않아요 (FK ON DELETE RESTRICT). 대신 상태를 '점검중'으로 바꿔 주세요.</p>
          </div>
        <?php endif; ?>
      </section>
    <?php endif; ?>
  </div>
</main>
<?php require_once __DIR__ . '/footer.php'; ?>