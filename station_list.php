<?php
/**
 * station_list.php : 대여소 검색 (SELECT)
 * 작성자 : 김수연 (1. DB 설계)
 *
 * 입력 컨트롤
 *   - select   : 생활권, 자치구
 *   - checkbox : 상태 (정상 / 점검중)
 *   - radio    : 한강공원 (전체 / 한강공원만 / 일반만), 정렬 기준
 *   - text     : 대여소명 검색
 *   - button   : 검색, 초기화
 *
 * 사용자 입력은 전부 Prepared Statement 로 바인딩한다.
 * 정렬 컬럼처럼 바인딩할 수 없는 값은 화이트리스트로만 허용한다.
 */

require_once __DIR__ . '/config.php';   // $conn (mysqli) — 6번 공통 파일
require_once __DIR__ . '/header.php';   // 공통 헤더·세션 — 6번 공통 파일

// 작성자: 김수연 — 화면 출력용 이스케이프
function h($s) {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

// 작성자: 김수연 — 셀렉트 박스 목록 (생활권, 자치구)
function load_districts(mysqli $conn) {
    $sql = "SELECT district_id, district_name, life_zone, district_type
              FROM district
             ORDER BY FIELD(life_zone, '도심권','동북권','서북권','서남권','동남권'), district_name";
    $rows = [];
    $res = $conn->query($sql);          // 사용자 입력 없음 → 일반 쿼리
    while ($r = $res->fetch_assoc()) {
        $rows[] = $r;
    }
    return $rows;
}

// ---------------------------------------------------------------------
// 1) 입력값 읽기 + 허용값 검사
// ---------------------------------------------------------------------
$LIFE_ZONES   = ['도심권', '동북권', '서북권', '서남권', '동남권'];
$STATUSES     = ['정상', '점검중'];
$HANGANG_OPTS = ['all', 'only', 'none'];
$SORT_SQL     = [                       // 화이트리스트: 화면 값 → ORDER BY 절
    'name'  => 's.station_name ASC',
    'rack'  => 's.rack_count DESC, s.station_name ASC',
    'zone'  => "FIELD(d.life_zone, '도심권','동북권','서북권','서남권','동남권'), d.district_name, s.station_name",
];

$searched    = isset($_GET['search']);
$life_zone   = in_array($_GET['life_zone'] ?? '', $LIFE_ZONES, true) ? $_GET['life_zone'] : '';
// 작성자: 정하윤 — 자치구는 지도·칩에서 여러 개 고를 수 있게 배열(district_ids[])로 받는다.
//   예전 주소의 district_id 하나짜리도 그대로 받아 준다. 숫자만 허용.
$district_ids = [];
foreach ((array)($_GET['district_ids'] ?? ($_GET['district_id'] ?? [])) as $v) {
    if (ctype_digit((string)$v) && (int)$v > 0) {
        $district_ids[] = (int)$v;
    }
}
$district_ids = array_values(array_unique($district_ids));
$name        = trim($_GET['name'] ?? '');
$hangang     = in_array($_GET['hangang'] ?? '', $HANGANG_OPTS, true) ? $_GET['hangang'] : 'all';
$sort        = array_key_exists($_GET['sort'] ?? '', $SORT_SQL) ? $_GET['sort'] : 'zone';

// 상태 체크박스: 처음 들어왔을 때는 둘 다 체크, 검색 후에는 체크한 것만
if ($searched) {
    $status = array_values(array_intersect($STATUSES, (array)($_GET['status'] ?? [])));
} else {
    $status = $STATUSES;
}

// ---------------------------------------------------------------------
// 2) 동적 WHERE 절 + 바인딩 파라미터 만들기
// ---------------------------------------------------------------------
$where  = [];
$types  = '';
$params = [];

if ($life_zone !== '') {
    $where[] = 'd.life_zone = ?';
    $types  .= 's';
    $params[] = $life_zone;
}
if (count($district_ids) > 0) {
    $where[] = 's.district_id IN (' . implode(',', array_fill(0, count($district_ids), '?')) . ')';
    $types  .= str_repeat('i', count($district_ids));
    foreach ($district_ids as $id) {
        $params[] = $id;
    }
}
if ($name !== '') {
    $where[] = 's.station_name LIKE ?';
    $types  .= 's';
    $params[] = '%' . $name . '%';
}
if (count($status) === 0) {
    $where[] = '1 = 0';                 // 상태를 하나도 안 고르면 결과 없음
} elseif (count($status) < count($STATUSES)) {
    $where[] = 's.status IN (' . implode(',', array_fill(0, count($status), '?')) . ')';
    $types  .= str_repeat('s', count($status));
    foreach ($status as $st) {
        $params[] = $st;
    }
}
if ($hangang === 'only') {
    $where[] = 's.hangang_park IS NOT NULL';
} elseif ($hangang === 'none') {
    $where[] = 's.hangang_park IS NULL';
}

$sql = "SELECT s.station_id, s.station_name, d.district_name, d.life_zone,
               d.district_type, s.rack_count, s.hangang_park, s.status
          FROM station s
          JOIN district d ON d.district_id = s.district_id"
     . (count($where) ? "\n         WHERE " . implode("\n           AND ", $where) : '')
     . "\n         ORDER BY " . $SORT_SQL[$sort];

// ---------------------------------------------------------------------
// 3) 실행
// ---------------------------------------------------------------------
$stmt = $conn->prepare($sql);
if ($types !== '') {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$result   = $stmt->get_result();
$stations = $result->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$districts = load_districts($conn);

// ---------------------------------------------------------------------
// 작성자: 정하윤 — 4) 지도·칩에 쓸 숫자 (사용자 입력 없는 고정 조회)
//   - 자치구별 '대여소 1곳당 하루 평균 이용건수' → 지도 색
//   - 자치구·생활권·상태별 대여소 수 → 칩 옆 숫자
// ---------------------------------------------------------------------
$map_avg = [];
$res = $conn->query(
    "SELECT s.district_id, SUM(r.rent_count) / COUNT(*) AS per_station_day
       FROM station s
       JOIN rental_daily r ON r.station_id = s.station_id
      GROUP BY s.district_id");
while ($r = $res->fetch_assoc()) {
    $map_avg[(int)$r['district_id']] = (float)$r['per_station_day'];
}
$res->free();

$cnt_district = [];
$cnt_zone     = [];
$cnt_status   = ['정상' => 0, '점검중' => 0];
$cnt_hangang  = 0;
$res = $conn->query(
    "SELECT s.district_id, s.status, s.hangang_park, d.life_zone
       FROM station s JOIN district d ON d.district_id = s.district_id");
while ($r = $res->fetch_assoc()) {
    $cnt_district[(int)$r['district_id']] = ($cnt_district[(int)$r['district_id']] ?? 0) + 1;
    $cnt_zone[$r['life_zone']] = ($cnt_zone[$r['life_zone']] ?? 0) + 1;
    $cnt_status[$r['status']] = ($cnt_status[$r['status']] ?? 0) + 1;
    $cnt_hangang += $r['hangang_park'] !== null ? 1 : 0;
}
$res->free();
$cnt_all = array_sum($cnt_status);
// ---------------------------------------------------------------------
// 작성자: 정하윤 — 5) 화면용 값 (지도 색 구간, '선택한 조건' 태그)
// ---------------------------------------------------------------------
$MAP = require __DIR__ . '/seoul_map.php';
$PALETTE = ['#C9F0DC', '#9BE3BF', '#5FD09A', '#22B877', '#0A8F53'];
$avg_min = $map_avg ? min($map_avg) : 0;
$avg_max = $map_avg ? max($map_avg) : 1;
$step    = max(($avg_max - $avg_min) / count($PALETTE), 0.0001);
$color_of = function ($v) use ($PALETTE, $avg_min, $step) {
    return $PALETTE[min(count($PALETTE) - 1, (int)floor(($v - $avg_min) / $step))];
};
$district_by_name = [];
$district_name_by_id = [];
foreach ($districts as $d) {
    $district_by_name[$d['district_name']] = $d;
    $district_name_by_id[(int)$d['district_id']] = $d['district_name'];
}
$HANGANG_LABEL = ['all' => '전체', 'only' => '한강공원만', 'none' => '일반만'];
$SORT_LABEL    = ['zone' => '생활권순', 'name' => '이름순', 'rack' => '거치대 많은 순'];

$tags = [];
$tags[] = [$life_zone !== '' ? $life_zone : '생활권 전체', $life_zone !== '' ? 'green' : 'gray'];
if ($district_ids) {
    foreach ($district_ids as $id) { $tags[] = [$district_name_by_id[$id] ?? $id, 'green']; }
} else {
    $tags[] = ['자치구 전체', 'gray'];
}
$tags[] = count($status) === count($STATUSES) ? ['상태 전체', 'gray'] : [count($status) ? implode('·', $status) : '상태 없음', 'green'];
if ($hangang !== 'all') { $tags[] = [$HANGANG_LABEL[$hangang], 'sky']; }
if ($name !== '') { $tags[] = ['"' . $name . '" 포함', 'green']; }
$tags[] = [$SORT_LABEL[$sort], 'gray'];
?>
<main class="container">
  <div class="page-head">
    <div class="ph-text">
      <h2>대여소 검색</h2>
      <p class="lead">조건을 골라 <?= $cnt_all ?>개 대여소 중 원하는 곳을 찾아보세요 · 지도에서 구를 눌러도 돼요</p>
    </div>
  </div>

  <!-- 작성자: 정하윤 — 검색 패널 (입력 이름·값은 예전과 같고, 자치구만 여러 개 선택) -->
  <form method="get" action="station_list.php" class="search-panel" id="station-search">
    <label class="search-bar">
      <?= ui_icon('search', 20) ?>
      <input type="text" name="name" value="<?= h($name) ?>" placeholder="대여소명으로 검색   예) 여의나루역" maxlength="50">
      <kbd>Enter</kbd>
    </label>

    <div class="filter-grid cols-2">
      <!-- 자치구: 지도 + 칩 -->
      <div class="filter-card map-card">
        <div class="fc-head">
          <div>자치구<p class="fc-note" style="font-weight:400">지도에서 구를 눌러 선택하세요 · 색이 있는 9개 구만 선택할 수 있어요</p></div>
          <span class="fc-meta"><a href="#" id="gu-clear">선택 해제</a></span>
        </div>
        <div class="fc-body">
          <div class="map-wrap">
            <svg class="seoul-map" viewBox="0 0 620 512" role="group" aria-label="서울 자치구 지도">
              <?php // 1) 데이터 없는 구 먼저, 2) 데이터 있는 구, 3) 선택된 구를 맨 위에 (테두리가 가려지지 않게)
              $layers = [[], [], []];
              foreach ($MAP as $gu => $m) {
                  $d  = $district_by_name[$gu] ?? null;
                  $id = $d ? (int)$d['district_id'] : 0;
                  $on = $id && in_array($id, $district_ids, true);
                  $layers[$d ? ($on ? 2 : 1) : 0][] = [$gu, $m, $id, $on];
              }
              foreach ($layers as $layer):
                  foreach ($layer as [$gu, $m, $id, $on]):
                      $avg = $id ? ($map_avg[$id] ?? null) : null; ?>
                <path class="gu<?= $id ? ' has-data' : '' ?><?= $on ? ' on' : '' ?>" d="<?= $m['d'] ?>"
                      fill="<?= $avg !== null ? $color_of($avg) : '#E9EBF0' ?>"
                      <?= $id ? 'data-id="' . $id . '"' : '' ?>>
                  <title><?= h($gu) ?><?= $avg !== null ? ' · 대여소 ' . ($cnt_district[$id] ?? 0) . '곳 · 1곳당 하루 평균 ' . number_format($avg, 1) . '건' : ' · 데이터 없음' ?></title>
                </path>
              <?php endforeach; endforeach; ?>
              <?php foreach ($MAP as $gu => $m):
                  $d = $district_by_name[$gu] ?? null;
                  if (!$d): ?>
                <text class="gu-name" x="<?= $m['x'] ?>" y="<?= $m['y'] ?>"><?= h($gu) ?></text>
              <?php else:
                  $id = (int)$d['district_id'];
                  $val = isset($map_avg[$id]) ? number_format($map_avg[$id]) : '-';
                  $w = mb_strlen($gu) * 11 + strlen($val) * 7 + 24; ?>
                <g class="pin<?= in_array($id, $district_ids, true) ? ' on' : '' ?>" data-pin="<?= $id ?>" transform="translate(<?= $m['x'] - $w / 2 ?> <?= $m['y'] - 10 ?>)">
                  <rect width="<?= $w ?>" height="20" rx="10"></rect>
                  <text x="9" y="10.5"><?= h($gu) ?> <tspan class="v"><?= $val ?></tspan></text>
                </g>
              <?php endif; endforeach; ?>
            </svg>
          </div>
          <div class="map-foot">
            <div class="legend">
              <p>대여소 1곳당 하루 평균 이용 (건)</p>
              <div class="sw">
                <?php foreach ($PALETTE as $i => $c): ?>
                  <span><i style="background:<?= $c ?>"></i><?= number_format($avg_min + $step * $i) ?>–<?= number_format($avg_min + $step * ($i + 1)) ?></span>
                <?php endforeach; ?>
                <span class="none"><i style="background:#E9EBF0"></i>데이터 없음</span>
              </div>
            </div>
          </div>
          <div class="chips" id="gu-chips">
            <?php foreach ($districts as $d): $id = (int)$d['district_id']; ?>
              <?= ui_chip('checkbox', 'district_ids[]', $id, $d['district_name'], in_array($id, $district_ids, true), $cnt_district[$id] ?? 0,
                          'id="gu-' . $id . '" data-zone="' . h($d['life_zone']) . '"') ?>
            <?php endforeach; ?>
          </div>
        </div>
      </div>

      <div class="filter-col">
        <details class="filter-card" open>
          <summary>생활권</summary>
          <div class="fc-body"><div class="chips">
            <?= ui_chip('radio', 'life_zone', '', '전체', $life_zone === '', $cnt_all, 'class="zone-radio"') ?>
            <?php foreach ($LIFE_ZONES as $z): ?>
              <?= ui_chip('radio', 'life_zone', $z, $z, $z === $life_zone, $cnt_zone[$z] ?? 0, 'class="zone-radio"') ?>
            <?php endforeach; ?>
          </div></div>
        </details>

        <details class="filter-card" open>
          <summary>상태</summary>
          <div class="fc-body"><div class="chips">
            <?php foreach ($STATUSES as $st): ?>
              <?= ui_chip('checkbox', 'status[]', $st, $st, in_array($st, $status, true), $cnt_status[$st] ?? 0) ?>
            <?php endforeach; ?>
          </div></div>
        </details>

        <details class="filter-card" open>
          <summary>정렬</summary>
          <div class="fc-body"><div class="chips">
            <?php foreach ($SORT_LABEL as $v => $label): ?>
              <?= ui_chip('radio', 'sort', $v, $label, $v === $sort) ?>
            <?php endforeach; ?>
          </div></div>
        </details>

        <details class="filter-card" <?= $hangang !== 'all' ? 'open' : '' ?>>
          <summary>한강공원 인접<span class="fc-meta"><?= h($HANGANG_LABEL[$hangang]) ?></span></summary>
          <div class="fc-body"><div class="chips">
            <?php foreach ($HANGANG_LABEL as $v => $label): ?>
              <?= ui_chip('radio', 'hangang', $v, $label, $v === $hangang, $v === 'only' ? $cnt_hangang : null) ?>
            <?php endforeach; ?>
          </div></div>
        </details>
      </div>
    </div>

    <?= ui_action_bar($tags, 'station_list.php', '검색하기', count($stations) . '개', 'name="search" value="1"') ?>
  </form>

  <!-- 검색 결과 -->
  <section class="panel">
    <div class="card-head">
      <div class="ch-text"><h3>검색 결과<span class="accent"><?= count($stations) ?></span></h3>
        <p><?= h(implode(' · ', array_map(function ($t) { return $t[0]; }, $tags))) ?></p></div>
      <span class="muted"><?= $cnt_all ?>개 중 <?= count($stations) ?>개</span>
    </div>
    <div class="table-wrap">
      <table class="result">
        <thead>
          <tr>
            <th>번호</th><th>대여소명</th><th>자치구</th><th>생활권</th>
            <th>유형</th><th class="num">거치대</th><th>상태</th>
          </tr>
        </thead>
        <tbody>
          <?php if (count($stations) === 0): ?>
            <tr><td colspan="7" class="empty">조건에 맞는 대여소가 없습니다.</td></tr>
          <?php else: foreach ($stations as $s): ?>
            <tr>
              <td class="muted"><?= (int)$s['station_id'] ?></td>
              <td><strong><?= h($s['station_name']) ?></strong>
                <?php if ($s['hangang_park'] !== null): ?> <?= ui_tag('한강 · ' . $s['hangang_park'], 'sky', false) ?><?php endif; ?></td>
              <td><?= h($s['district_name']) ?></td>
              <td><?= ui_tag($s['life_zone'], 'gray', false) ?></td>
              <td class="muted"><?= h($s['district_type']) ?></td>
              <td class="num"><strong><?= (int)$s['rack_count'] ?></strong> <small class="muted">대</small></td>
              <td><?= ui_tag($s['status'], ui_status_tone($s['status'])) ?></td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </section>
</main>

<script>
// 작성자: 정하윤 — 지도와 자치구 칩 연결, 생활권을 고르면 그 생활권 자치구만 보이게
//   (화면 편의 기능. 서버는 district_ids[] 값을 다시 검사한다)
(function () {
  var form = document.getElementById('station-search');
  function box(id) { return document.getElementById('gu-' + id); }
  function paint(id) {
    var on = box(id) && box(id).checked;
    var path = form.querySelector('.seoul-map .gu[data-id="' + id + '"]');
    var pin = form.querySelector('.seoul-map .pin[data-pin="' + id + '"]');
    if (path) { path.classList.toggle('on', on); if (on) path.parentNode.insertBefore(path, form.querySelector('.seoul-map .gu-name, .seoul-map .pin')); }
    if (pin) pin.classList.toggle('on', on);
  }
  form.querySelectorAll('.seoul-map .gu.has-data').forEach(function (p) {
    p.addEventListener('click', function () {
      var b = box(p.getAttribute('data-id'));
      if (!b || b.closest('.chip').hidden) return;
      b.checked = !b.checked;
      paint(p.getAttribute('data-id'));
    });
  });
  form.querySelectorAll('#gu-chips input').forEach(function (b) {
    b.addEventListener('change', function () { paint(b.value); });
  });
  document.getElementById('gu-clear').addEventListener('click', function (e) {
    e.preventDefault();
    form.querySelectorAll('#gu-chips input').forEach(function (b) { b.checked = false; paint(b.value); });
  });
  function zoneFilter() {
    var z = (form.querySelector('.zone-radio:checked') || {}).value || '';
    form.querySelectorAll('#gu-chips input').forEach(function (b) {
      var show = z === '' || b.getAttribute('data-zone') === z;
      b.closest('.chip').hidden = !show;
      if (!show && b.checked) { b.checked = false; paint(b.value); }
    });
  }
  form.querySelectorAll('.zone-radio').forEach(function (r) { r.addEventListener('change', zoneFilter); });
  zoneFilter();
})();
</script>
<?php
if (file_exists(__DIR__ . '/footer.php')) {
    require_once __DIR__ . '/footer.php';
}
