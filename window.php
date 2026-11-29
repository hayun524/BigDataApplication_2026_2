<?php
/**
 * window.php : 이용량 추세 — 이동평균·전일 대비·누적합 (지침 2-(4)-4 Windowing)
 * 작성자 : 왕은서 (5. 분석 B 인수 — 랭킹·추세)
 *
 * 무엇을 보여주나
 *   - 선택한 대상(서울 45개 전체 / 자치구 / 대여소)의 날짜별 지표를 만들고
 *     윈도우 함수로 N일 이동평균, 전일 대비 증감(LAG), 기간 누적합을 계산한다.
 *   - 같은 날의 평균기온과 기온 이동평균도 함께 보여주고, 기온·이용량 상관계수를 계산한다.
 *   - 이동평균이 기간 첫날부터 제대로 나오도록 시작일보다 (N-1)일 앞의 데이터까지 읽어서
 *     계산한 뒤, 화면에는 선택한 기간만 보여준다.
 *
 * 입력 컨트롤 (지침 2-(5))
 *   - radio    : 대상(전체 / 자치구 / 대여소), 이동평균 기간(3·7·14·30일)
 *   - select   : 자치구, 대여소, 지표
 *   - date     : 시작일, 종료일
 *   - checkbox : 표에 보일 열(전일 대비, 누적합, 기온)
 *   - button   : 조회, 초기화, 빠른 기간(봄·여름·가을·겨울)
 *
 * 보안 (지침 2-(4) Prepared Statement)
 *   - 날짜, 자치구, 대여소 번호는 ? 로 바인딩한다.
 *   - 이동평균 기간(정수)과 지표 컬럼은 허용 목록에서만 고른다.
 */

$page_title = '추세';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/header.php';

// ---------------------------------------------------------------------
// 작성자: 왕은서 — 공통 도우미
// ---------------------------------------------------------------------
function wd_h($s) {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function wd_valid_date($value, $min, $max) {
    if (!is_string($value) || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value)) {
        return false;
    }
    $d = DateTime::createFromFormat('!Y-m-d', $value);
    return $d && $d->format('Y-m-d') === $value && $value >= $min && $value <= $max;
}

// 작성자: 왕은서 — 피어슨 상관계수 (기온과 이용량이 같이 움직이는 정도, -1 ~ 1)
function wd_corr(array $x, array $y) {
    $n = count($x);
    if ($n < 3) {
        return null;
    }
    $mx = array_sum($x) / $n;
    $my = array_sum($y) / $n;
    $sxy = $sxx = $syy = 0.0;
    for ($i = 0; $i < $n; $i++) {
        $dx = $x[$i] - $mx;
        $dy = $y[$i] - $my;
        $sxy += $dx * $dy;
        $sxx += $dx * $dx;
        $syy += $dy * $dy;
    }
    return ($sxx > 0 && $syy > 0) ? $sxy / sqrt($sxx * $syy) : null;
}

// ---------------------------------------------------------------------
// 작성자: 왕은서 — 허용 목록 (화이트리스트)
// ---------------------------------------------------------------------
$TARGETS = ['all' => '서울 45개 대여소 전체', 'district' => '자치구', 'station' => '대여소'];
$WINDOWS = [3, 7, 14, 30];
$METRICS = [
    'rent'     => ['label' => '이용건수', 'sql' => 'SUM(r.rent_count)',              'unit' => '건', 'dec' => 0],
    'minutes'  => ['label' => '이용시간', 'sql' => 'SUM(r.total_minutes)',           'unit' => '분', 'dec' => 0],
    'distance' => ['label' => '이동거리', 'sql' => 'SUM(r.total_distance_m) / 1000', 'unit' => 'km', 'dec' => 1],
];
$COLUMNS = ['diff' => '전일 대비 (LAG)', 'cum' => '누적합', 'temp' => '기온'];
$SEASONS = ['봄' => ['03-01', '05-31'], '여름' => ['06-01', '08-31'], '가을' => ['09-01', '11-30'], '겨울' => ['12-01', '12-31']];

// ---------------------------------------------------------------------
// 작성자: 왕은서 — 데이터 기간, 자치구·대여소 목록 (선택 상자용)
// ---------------------------------------------------------------------
$range = $conn->query("SELECT MIN(rent_date) AS min_d, MAX(rent_date) AS max_d FROM rental_daily")->fetch_assoc();
$data_min = $range['min_d'] ?: date('Y-m-d');
$data_max = $range['max_d'] ?: $data_min;
$data_year = substr($data_min, 0, 4);

$districts = $conn->query(
    "SELECT d.district_id, d.district_name
       FROM district d
      WHERE EXISTS (SELECT 1 FROM station s WHERE s.district_id = d.district_id)
      ORDER BY d.district_name"
)->fetch_all(MYSQLI_ASSOC);
$stations = $conn->query(
    "SELECT s.station_id, s.station_name, s.district_id, d.district_name
       FROM station s JOIN district d ON d.district_id = s.district_id
      ORDER BY d.district_name, s.station_name"
)->fetch_all(MYSQLI_ASSOC);
$district_ids = array_map('intval', array_column($districts, 'district_id'));
$station_ids  = array_map('intval', array_column($stations, 'station_id'));

// ---------------------------------------------------------------------
// 작성자: 왕은서 — 사용자 입력 읽기 + 검사 (기본값: 전체, 4~6월, 7일 이동평균)
// ---------------------------------------------------------------------
$searched   = isset($_GET['search']);
$target     = is_string($_GET['target'] ?? null) && isset($TARGETS[$_GET['target']]) ? $_GET['target'] : 'all';
$district   = filter_var($_GET['district'] ?? 0, FILTER_VALIDATE_INT);
$station    = filter_var($_GET['station'] ?? 0, FILTER_VALIDATE_INT);
$metric_key = is_string($_GET['metric'] ?? null) && isset($METRICS[$_GET['metric']]) ? $_GET['metric'] : 'rent';
$win        = filter_var($_GET['win'] ?? 7, FILTER_VALIDATE_INT);
if (!in_array($win, $WINDOWS, true)) {
    $win = 7;
}
$default_from = max($data_min, $data_year . '-04-01');
$default_to   = min($data_max, $data_year . '-06-30');
$date_from = wd_valid_date($_GET['date_from'] ?? '', $data_min, $data_max) ? $_GET['date_from'] : $default_from;
$date_to   = wd_valid_date($_GET['date_to'] ?? '', $data_min, $data_max) ? $_GET['date_to'] : $default_to;
$requested_columns = $_GET['show'] ?? [];
$requested_columns = is_array($requested_columns) ? array_filter($requested_columns, 'is_string') : [];
$show = $searched ? array_values(array_intersect(array_keys($COLUMNS), $requested_columns)) : array_keys($COLUMNS);

$notice = '';
if ($date_from > $date_to) {
    [$date_from, $date_to] = [$date_to, $date_from];
    $notice = '시작일이 종료일보다 늦어 두 날짜를 바꿔서 조회했어요.';
}
if ($target === 'district' && !in_array($district, $district_ids, true)) {
    $district = $district_ids[0] ?? 0;
}
if ($target === 'station' && !in_array($station, $station_ids, true)) {
    $station = $station_ids[0] ?? 0;
}

// 이동평균용으로 시작일보다 (N-1)일 앞부터 읽기 (데이터 첫날보다 앞으로는 가지 않음)
$read_from = (new DateTime($date_from))->modify('-' . ($win - 1) . ' days')->format('Y-m-d');
$read_from = max($read_from, $data_min);

// ---------------------------------------------------------------------
// 작성자: 왕은서 — 추세 쿼리 (지침 2-(4)-4 Windowing)
//   daily : 날짜별 지표 (대상 조건 적용) + 날씨
//   AVG() OVER (ROWS BETWEEN N-1 PRECEDING AND CURRENT ROW) → N일 이동평균
//   LAG() OVER (ORDER BY 날짜)                              → 전일 값 (증감 계산)
//   SUM() OVER (ROWS UNBOUNDED PRECEDING)                    → 선택 기간 누적합
// ---------------------------------------------------------------------
$target_filter = '';
$t_types  = '';
$t_params = [];
if ($target === 'district') {
    $target_filter = ' AND s.district_id = ?';
    $t_types = 'i';
    $t_params[] = $district;
} elseif ($target === 'station') {
    $target_filter = ' AND r.station_id = ?';
    $t_types = 'i';
    $t_params[] = $station;
}
$metric_sql = $METRICS[$metric_key]['sql'];
$frame = 'ROWS BETWEEN ' . ($win - 1) . ' PRECEDING AND CURRENT ROW';   // $win 은 허용 목록의 정수

$sql = "
WITH rental_totals AS (
    SELECT r.rent_date, {$metric_sql} AS val
      FROM rental_daily r
      JOIN station  s ON s.station_id   = r.station_id
     WHERE r.rent_date BETWEEN ? AND ?{$target_filter}
     GROUP BY r.rent_date
),
daily AS (
    SELECT c.cal_date AS rent_date, r.val,
           w.avg_temp, w.precipitation, w.weather_type, c.day_name, c.day_type
      FROM calendar c
      LEFT JOIN rental_totals r ON r.rent_date = c.cal_date
      LEFT JOIN weather w ON w.weather_date = c.cal_date
     WHERE c.cal_date BETWEEN ? AND ?
),
windowed AS (
    SELECT rent_date, val, avg_temp, precipitation, weather_type, day_name, day_type,
           AVG(val)      OVER (ORDER BY rent_date {$frame}) AS ma,
           COUNT(val)    OVER (ORDER BY rent_date {$frame}) AS ma_days,
           AVG(avg_temp) OVER (ORDER BY rent_date {$frame}) AS temp_ma,
           LAG(val)      OVER (ORDER BY rent_date)          AS prev_val,
           SUM(CASE WHEN rent_date >= ? THEN val END)
                         OVER (ORDER BY rent_date ROWS UNBOUNDED PRECEDING) AS cum
      FROM daily
)
SELECT *
  FROM windowed
 WHERE rent_date BETWEEN ? AND ?
 ORDER BY rent_date";

$rows = [];
$error = '';
try {
    $stmt = $conn->prepare($sql);
    $types  = 'ss' . $t_types . 'sssss';
    $params = array_merge([$read_from, $date_to], $t_params, [$read_from, $date_to, $date_from, $date_from, $date_to]);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
} catch (mysqli_sql_exception $e) {
    $error = '추세를 계산하지 못했어요: ' . $e->getMessage();
}

// ---------------------------------------------------------------------
// 작성자: 왕은서 — 요약 (기간 합계·평균, 이동평균 최고·최저, 기온 상관계수)
// ---------------------------------------------------------------------
$metric = $METRICS[$metric_key];
$fmt = function ($n, $dec = 0) { return $n === null ? '-' : number_format((float)$n, $dec); };
$summary = null;
$observations = array_filter($rows, function ($r) { return $r['val'] !== null; });
if ($observations) {
    $vals = array_column($observations, 'val');
    $pairs = array_filter($observations, function ($r) { return $r['avg_temp'] !== null; });
    $peak = $low = reset($observations);
    foreach ($rows as $r) {
        if ($r['ma'] === null) {
            continue;
        }
        if ((float)$r['ma'] > (float)$peak['ma']) { $peak = $r; }
        if ((float)$r['ma'] < (float)$low['ma'])  { $low = $r; }
    }
    $summary = [
        'days'  => count($rows),
        'observed_days' => count($observations),
        'total' => array_sum($vals),
        'avg'   => array_sum($vals) / count($vals),
        'peak'  => $peak,
        'low'   => $low,
        'corr'  => wd_corr(array_column($pairs, 'avg_temp'), array_column($pairs, 'val')),
    ];
}

// 대상 이름 (제목용)
$target_name = $TARGETS['all'];
if ($target === 'district') {
    foreach ($districts as $d) { if ((int)$d['district_id'] === $district) { $target_name = $d['district_name']; } }
} elseif ($target === 'station') {
    foreach ($stations as $st) { if ((int)$st['station_id'] === $station) { $target_name = $st['station_name'] . ' (' . $st['district_name'] . ')'; } }
}

// ---------------------------------------------------------------------
// 작성자: 왕은서 — 추세 그래프 (외부 라이브러리 없이 SVG로 직접 그림)
//   회색 선: 날짜별 값 / 초록 선: N일 이동평균 / 주황 점선: 기온 이동평균(오른쪽 축)
// ---------------------------------------------------------------------
function wd_chart(array $rows, $win, $unit) {
    $n = count($rows);
    if ($n < 2) {
        return '';
    }
    $W = 900; $H = 280; $L = 56; $R = 46; $T = 16; $B = 30;
    $pw = $W - $L - $R; $ph = $H - $T - $B;
    $vals = array_map(function ($r) { return (float)$r['val']; }, $rows);
    $vmax = max($vals) ?: 1;
    $temps = array_filter(array_column($rows, 'temp_ma'), function ($value) { return $value !== null; });
    $temps = $temps ?: [0];
    $tmin = floor(min($temps) / 5) * 5; $tmax = ceil(max($temps) / 5) * 5;
    if ($tmax <= $tmin) { $tmax = $tmin + 5; }
    $x = function ($i) use ($L, $pw, $n) { return $L + $pw * $i / ($n - 1); };
    $y = function ($v) use ($T, $ph, $vmax) { return $T + $ph * (1 - $v / $vmax); };
    $yt = function ($t) use ($T, $ph, $tmin, $tmax) { return $T + $ph * (1 - ($t - $tmin) / ($tmax - $tmin)); };
    $path = function ($key, $fy) use ($rows, $x) {
        $d = '';
        $drawing = false;
        foreach ($rows as $i => $r) {
            if ($r[$key] === null) {
                $drawing = false;
                continue;
            }
            $d .= ($drawing ? 'L' : 'M') . round($x($i), 1) . ' ' . round($fy((float)$r[$key]), 1);
            $drawing = true;
        }
        return $d;
    };
    $svg = '<svg class="wd-chart" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="날짜별 값과 이동평균, 기온 추세">';
    for ($k = 0; $k <= 4; $k++) {                       // 가로 눈금 (왼쪽: 값, 오른쪽: 기온)
        $gy = $T + $ph * $k / 4;
        $svg .= '<line x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . $gy . '" y2="' . $gy . '" class="wd-grid"/>';
        $svg .= '<text x="' . ($L - 6) . '" y="' . ($gy + 4) . '" text-anchor="end" class="wd-axis">' . number_format($vmax * (1 - $k / 4)) . '</text>';
        $svg .= '<text x="' . ($W - $R + 6) . '" y="' . ($gy + 4) . '" class="wd-axis wd-temp-axis">' . round($tmax - ($tmax - $tmin) * $k / 4) . '℃</text>';
    }
    $step = max(1, (int)ceil($n / 8));                  // 아래 날짜 눈금 (최대 8~9개)
    for ($i = 0; $i < $n; $i += $step) {
        $svg .= '<text x="' . round($x($i), 1) . '" y="' . ($H - 8) . '" text-anchor="middle" class="wd-axis">' . substr($rows[$i]['rent_date'], 5) . '</text>';
    }
    $svg .= '<path d="' . $path('val', $y) . '" class="wd-line-raw"/>';
    $svg .= '<path d="' . $path('temp_ma', $yt) . '" class="wd-line-temp"/>';
    $svg .= '<path d="' . $path('ma', $y) . '" class="wd-line-ma"/>';
    $svg .= '</svg>';
    $svg .= '<div class="wd-legend"><span class="wd-k-raw"></span>날짜별 값(' . $unit . ') <span class="wd-k-ma"></span>' . $win
          . '일 이동평균 <span class="wd-k-temp"></span>기온 ' . $win . '일 이동평균(오른쪽 축)</div>';
    return $svg;
}

function wd_season_url($from, $to) {
    $q = $_GET;
    $q['search'] = '1';
    $q['date_from'] = $from;
    $q['date_to'] = $to;
    return 'window.php?' . http_build_query($q);
}
?>
<main class="container wd-page">
  <div class="page-head">
    <div class="ph-text">
      <h2>이용량 추세</h2>
      <p class="lead">날짜별 값에 N일 이동평균·전일 대비(LAG)·누적합을 윈도우 함수로 붙여 흐름을 보고, 기온과 함께 비교해요</p>
    </div>
  </div>

  <!-- 작성자: 왕은서 — 조건 입력 폼 (지침 2-(5) 다양한 입력 컨트롤) / 화면: 정하윤 -->
  <form class="search-panel wd-form" method="get" action="window.php" id="wd-form">
    <input type="hidden" name="search" value="1">
    <div class="filter-grid">
      <div class="filter-col">
        <div class="filter-card">
          <div class="fc-head">분석 대상</div>
          <div class="fc-body">
            <?php $target_opts = []; foreach ($TARGETS as $k => $label) { $target_opts[$k] = $k === 'all' ? '전체' : $label; } ?>
            <?= ui_segment('target', $target_opts, $target) ?>
            <label class="field wd-district"><span>자치구</span>
              <select name="district">
                <?php foreach ($districts as $d): ?>
                  <option value="<?= (int)$d['district_id'] ?>" <?= (int)$d['district_id'] === $district ? 'selected' : '' ?>><?= wd_h($d['district_name']) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label class="field wd-station"><span>대여소</span>
              <select name="station">
                <?php $prev_d = null; foreach ($stations as $st):
                    if ($st['district_name'] !== $prev_d): if ($prev_d !== null) echo '</optgroup>'; ?>
                      <optgroup label="<?= wd_h($st['district_name']) ?>">
                    <?php $prev_d = $st['district_name']; endif; ?>
                    <option value="<?= (int)$st['station_id'] ?>" <?= (int)$st['station_id'] === $station ? 'selected' : '' ?>><?= wd_h($st['station_name']) ?></option>
                <?php endforeach; if ($prev_d !== null) echo '</optgroup>'; ?>
              </select>
            </label>
            <p class="fc-note wd-all-note">'전체'는 서울 45개 대여소를 합쳐서 봐요</p>
          </div>
        </div>
      </div>

      <div class="filter-col">
        <details class="filter-card" open>
          <summary>기간<span class="fc-meta"><?= (int)((strtotime($date_to) - strtotime($date_from)) / 86400) + 1 ?>일</span></summary>
          <div class="fc-body">
            <div class="date-range">
              <input type="date" name="date_from" id="wdf" value="<?= wd_h($date_from) ?>" min="<?= wd_h($data_min) ?>" max="<?= wd_h($data_max) ?>">
              <span class="tilde">~</span>
              <input type="date" name="date_to" id="wdt" value="<?= wd_h($date_to) ?>" min="<?= wd_h($data_min) ?>" max="<?= wd_h($data_max) ?>">
            </div>
            <p class="fc-sub">빠른 선택</p>
            <div class="chips">
              <?php foreach ($SEASONS as $name => [$f, $t]):
                  $ff = $data_year . '-' . $f; $tt = $data_year . '-' . $t; ?>
                <button type="button" class="chip <?= $ff === $date_from && $tt === $date_to ? 'on' : '' ?>" data-from="<?= wd_h($ff) ?>" data-to="<?= wd_h($tt) ?>"><span><?= $name ?></span></button>
              <?php endforeach; ?>
              <button type="button" class="chip <?= $date_from === $data_min && $date_to === $data_max ? 'on' : '' ?>" data-from="<?= wd_h($data_min) ?>" data-to="<?= wd_h($data_max) ?>"><span>1년</span></button>
            </div>
          </div>
        </details>
        <details class="filter-card" open>
          <summary>지표</summary>
          <div class="fc-body"><div class="chips">
            <?php foreach ($METRICS as $k => $m): ?>
              <?= ui_chip('radio', 'metric', $k, $m['label'], $k === $metric_key) ?>
            <?php endforeach; ?>
          </div></div>
        </details>
      </div>

      <div class="filter-col">
        <details class="filter-card" open>
          <summary>이동평균 기간</summary>
          <div class="fc-body"><div class="chips">
            <?php foreach ($WINDOWS as $n): ?>
              <?= ui_chip('radio', 'win', $n, $n . '일', $n === $win) ?>
            <?php endforeach; ?>
          </div></div>
        </details>
        <details class="filter-card" open>
          <summary>표에 보일 열<span class="fc-meta"><?= count($show) ?>개</span></summary>
          <div class="fc-body"><div class="chips">
            <?php foreach ($COLUMNS as $k => $label): ?>
              <?= ui_chip('checkbox', 'show[]', $k, $label, in_array($k, $show, true)) ?>
            <?php endforeach; ?>
          </div></div>
        </details>
      </div>
    </div>
    <?php
    $wd_tags = [[$target_name, 'green'], [$metric['label'], 'gray'],
                [str_replace('-', '.', $date_from) . ' – ' . str_replace('-', '.', $date_to), 'gray'], [$win . '일 이동평균', 'gray']];
    ?>
    <?= ui_action_bar($wd_tags, 'window.php', '조회하기', $summary ? $summary['days'] . '일' : null) ?>
  </form>

  <?php if ($notice): ?><?= ui_msg('notice', $notice) ?><?php endif; ?>
  <?php if ($error): ?><?= ui_msg('error', $error) ?><?php endif; ?>

  <?php if ($summary): $p = $summary['peak']; $lo = $summary['low']; $c = $summary['corr']; ?>
  <!-- 작성자: 왕은서 — 요약 숫자 -->
  <section class="kpis">
    <div class="kpi"><span class="k-ico"><?= ui_icon('sum', 20) ?></span><div class="k-text"><span>기간 합계</span><strong><?= $fmt($summary['total'], $metric['dec']) ?></strong><small><?= $metric['unit'] ?></small>
      <span class="k-sub">기록 <?= $summary['observed_days'] ?>/<?= $summary['days'] ?>일</span></div></div>
    <div class="kpi"><span class="k-ico ico-blue"><?= ui_icon('calendar', 20) ?></span><div class="k-text"><span>하루 평균</span><strong><?= $fmt($summary['avg'], $metric['dec'] ?: 1) ?></strong><small><?= $metric['unit'] ?></small></div></div>
    <div class="kpi"><span class="k-ico ico-yellow"><?= ui_icon('up', 20) ?></span><div class="k-text"><span><?= $win ?>일 이동평균 최고 · <?= wd_h(substr($p['rent_date'], 5)) ?></span><strong><?= $fmt($p['ma'], 1) ?></strong>
      <span class="k-sub">최저 <?= $fmt($lo['ma'], 1) ?> (<?= wd_h(substr($lo['rent_date'], 5)) ?>)</span></div></div>
    <div class="kpi"><span class="k-ico ico-orange"><?= ui_icon('thermo', 20) ?></span><div class="k-text"><span>기온 × 이용량 상관계수</span><strong><?= $c === null ? '-' : 'r = ' . $fmt($c, 2) ?></strong>
      <span class="k-sub"><?= $c === null ? '' : ($c >= 0.3 ? '따뜻할수록 많이 탐' : ($c <= -0.3 ? '추울수록 많이 탐' : '뚜렷한 관계 없음')) ?></span></div></div>
  </section>

  <!-- 작성자: 왕은서 — 추세 그래프 -->
  <section class="panel">
    <div class="card-head"><div class="ch-text"><h3><?= wd_h($target_name) ?> · <?= wd_h($metric['label']) ?> 추세</h3>
      <p><?= wd_h($date_from) ?> ~ <?= wd_h($date_to) ?> · 선 = <?= $win ?>일 이동평균</p></div></div>
    <?= wd_chart($rows, $win, $metric['unit']) ?>
  </section>

  <!-- 작성자: 왕은서 — 날짜별 표 (윈도우 함수 결과) -->
  <section class="panel">
    <div class="card-head"><div class="ch-text"><h3>날짜별 값<span class="accent"><?= $summary['days'] ?>일</span></h3>
      <p>주말·공휴일은 날짜가 빨간색이에요 · 이동평균 옆 (n일치)는 앞쪽 데이터가 모자란 날</p></div></div>
    <div class="table-wrap wd-table-wrap">
      <table class="result">
        <thead>
          <tr>
            <th>날짜</th><th>날씨</th>
            <th class="num"><?= wd_h($metric['label']) ?></th>
            <th class="num"><?= $win ?>일 이동평균</th>
            <?php if (in_array('diff', $show, true)): ?><th>전일 대비</th><?php endif; ?>
            <?php if (in_array('cum', $show, true)): ?><th class="num">누적합</th><?php endif; ?>
            <?php if (in_array('temp', $show, true)): ?><th>평균기온</th><th class="num">기온 <?= $win ?>일 평균</th><?php endif; ?>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($rows as $r):
              $diff = ($r['val'] === null || $r['prev_val'] === null) ? null : (float)$r['val'] - (float)$r['prev_val'];
              $rate = ($diff === null || (float)$r['prev_val'] == 0) ? null : $diff / (float)$r['prev_val'] * 100; ?>
            <tr class="<?= $r['day_type'] === '휴일' ? 'wd-wkend' : '' ?>">
              <td class="nowrap"><strong><?= wd_h($r['rent_date']) ?></strong> <span class="muted"><?= wd_h(mb_substr($r['day_name'], 0, 1)) ?></span></td>
              <td class="nowrap"><?= $r['weather_type'] ? ui_tag($r['weather_type'], ui_weather_tone($r['weather_type'])) : '-' ?><?= (float)$r['precipitation'] > 0 ? ' <span class="wd-sub">' . $fmt($r['precipitation'], 1) . 'mm</span>' : '' ?></td>
              <td class="num"><strong><?= $fmt($r['val'], $metric['dec']) ?></strong></td>
              <td class="num st-ok"><?= $fmt($r['ma'], 1) ?><?= (int)$r['ma_days'] < $win ? ' <span class="wd-partial">(' . (int)$r['ma_days'] . '일치)</span>' : '' ?></td>
              <?php if (in_array('diff', $show, true)): ?>
                <td class="nowrap">
                  <?php if ($diff === null): ?><span class="muted">-</span>
                  <?php else: ?><?= ui_tag(($diff >= 0 ? '▲ ' : '▼ ') . $fmt(abs($diff), $metric['dec']), $diff >= 0 ? 'green' : 'red', false) ?>
                    <?php if ($rate !== null): ?><span class="wd-sub"><?= ($rate > 0 ? '+' : '') . $fmt($rate, 1) ?>%</span><?php endif; ?>
                  <?php endif; ?>
                </td>
              <?php endif; ?>
              <?php if (in_array('cum', $show, true)): ?><td class="num muted"><?= $fmt($r['cum'], $metric['dec']) ?></td><?php endif; ?>
              <?php if (in_array('temp', $show, true)): ?>
                <td><?= $r['avg_temp'] === null ? '-' : ui_tag($fmt($r['avg_temp'], 1) . '℃', ui_temp_tone($r['avg_temp'])) ?></td>
                <td class="num muted"><?= $r['temp_ma'] === null ? '-' : $fmt($r['temp_ma'], 1) . '℃' ?></td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
  <?php elseif (!$error): ?>
    <?= ui_msg('notice', '조건에 맞는 데이터가 없어요. 기간이나 대상을 바꿔 보세요.') ?>
  <?php endif; ?>
</main>

<script>
// 작성자: 왕은서 — 대상에 따라 자치구/대여소 선택 상자만 보이게 (화면 편의 기능, 서버에서도 다시 검사함)
//   화면 연결: 정하윤 — 빠른 기간 칩은 날짜 칸만 채우고 [조회하기]로 검색
(function () {
  var form = document.getElementById('wd-form');
  function sync() {
    var t = form.querySelector('input[name=target]:checked').value;
    form.querySelector('.wd-district').classList.toggle('wd-hidden', t !== 'district');
    form.querySelector('.wd-station').classList.toggle('wd-hidden', t !== 'station');
    form.querySelector('.wd-all-note').classList.toggle('wd-hidden', t !== 'all');
  }
  form.querySelectorAll('input[name=target]').forEach(function (el) { el.addEventListener('change', sync); });
  sync();
  var f = document.getElementById('wdf'), t = document.getElementById('wdt');
  form.querySelectorAll('[data-from]').forEach(function (b) {
    b.addEventListener('click', function () {
      f.value = b.getAttribute('data-from'); t.value = b.getAttribute('data-to');
      form.querySelectorAll('[data-from]').forEach(function (x) { x.classList.toggle('on', x === b); });
    });
  });
})();
</script>
<?php require_once __DIR__ . '/footer.php'; ?>
