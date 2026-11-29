<?php
/**
 * weather_manage.php : 날씨 기록 조회(SELECT) · 수정(UPDATE)
 * 작성자 : 정서진 (2. 데이터)
 *
 * 입력 컨트롤
 *   - date     : 시작일, 종료일
 *   - checkbox : 날씨 (맑음 / 흐림 / 비 / 눈)
 *   - select   : 기온 구간
 *   - number   : 최소 강수량(mm), 수정 폼의 기온·강수·습도 등
 *   - radio    : 정렬 기준
 *   - button   : 검색, 초기화, 수정 저장, 취소
 *
 * - 사용자 입력은 전부 Prepared Statement 로 바인딩한다.
 *   정렬 기준처럼 바인딩할 수 없는 값은 화이트리스트로만 허용한다.
 * - 수정은 관리자(role = 'admin')만 가능하다. (세션 role 확인)
 * - weather_type(날씨 구분), temp_band(기온 구간)는 생성 컬럼이라
 *   기온·강수·눈 값을 수정하면 DB가 자동으로 다시 계산한다.
 * - 세션 사용 : 마지막 검색 조건(수정 후 같은 목록으로 돌아오기),
 *               처리 결과 메시지(flash), 수정 폼 CSRF 토큰
 */

require_once __DIR__ . '/config.php';   // $conn (mysqli), 세션 시작 — 6번 공통 파일
require_once __DIR__ . '/header.php';   // 로그인 확인, 메뉴 — 6번 공통 파일

// 작성자: 정서진 — 화면 출력용 이스케이프
function h($s) {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

// 작성자: 정서진 — 'YYYY-MM-DD' 형식이고 2024년 날짜인지 검사
function valid_date($s) {
    $d = DateTime::createFromFormat('Y-m-d', $s);
    return $d && $d->format('Y-m-d') === $s && $s >= '2024-01-01' && $s <= '2024-12-31';
}

// 작성자: 정서진 — 숫자 입력 읽기 (빈칸이면 null, 숫자가 아니면 false)
function read_num($key) {
    $v = trim($_POST[$key] ?? '');
    if ($v === '') {
        return null;
    }
    return is_numeric($v) ? round((float)$v, 1) : false;
}

$is_admin = ($_SESSION['role'] ?? '') === 'admin';

// ---------------------------------------------------------------------
// 작성자: 정서진 — 허용값 (화이트리스트)
// ---------------------------------------------------------------------
$WEATHER_TYPES = ['맑음', '흐림', '비', '눈'];
$TEMP_BANDS    = ['영하', '0~10', '10~20', '20~28', '28+'];
$SORT_SQL      = [
    'date_asc'  => 'w.weather_date ASC',
    'date_desc' => 'w.weather_date DESC',
    'temp_desc' => 'w.avg_temp DESC, w.weather_date ASC',
    'temp_asc'  => 'w.avg_temp ASC, w.weather_date ASC',
    'rain_desc' => 'w.precipitation DESC, w.weather_date ASC',
];
$SORT_LABEL    = [
    'date_asc' => '날짜순', 'date_desc' => '최근순', 'temp_desc' => '더운 날순',
    'temp_asc' => '추운 날순', 'rain_desc' => '비 많이 온 순',
];

// 수정 폼 항목 : 컬럼 => [화면 이름, 최소, 최대, 빈칸 허용]
// (dbcreate.sql 의 NOT NULL·CHECK 조건과 같게 맞춤)
$EDIT_FIELDS = [
    'avg_temp'      => ['평균기온(℃)',   -40, 50,  false],
    'min_temp'      => ['최저기온(℃)',   -40, 50,  true],
    'max_temp'      => ['최고기온(℃)',   -40, 50,  true],
    'precipitation' => ['강수량(mm)',      0, 999, false],
    'rain_hours'    => ['강수 시간(hr)',   0, 24,  false],
    'avg_humidity'  => ['평균 습도(%)',    0, 100, true],
    'avg_wind'      => ['평균 풍속(m/s)',  0, 99,  true],
    'avg_cloud'     => ['평균 전운량(0~10)', 0, 10, true],
    'new_snow_cm'   => ['새로 내린 눈(cm)', 0, 999, false],
    'snow_depth_cm' => ['쌓인 눈(cm)',     0, 999, false],
];

if (empty($_SESSION['weather_csrf'])) {
    $_SESSION['weather_csrf'] = bin2hex(random_bytes(16));
}

// ---------------------------------------------------------------------
// 작성자: 정서진 — 1) 수정 처리 (POST → UPDATE → 목록으로 리다이렉트)
// ---------------------------------------------------------------------
$edit_errors = [];
$edit_input  = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update') {
    $edit_date = $_POST['weather_date'] ?? '';

    if (!$is_admin) {
        $edit_errors[] = '날씨 기록 수정은 관리자만 할 수 있습니다.';
    } elseif (!hash_equals($_SESSION['weather_csrf'], $_POST['csrf'] ?? '')) {
        $edit_errors[] = '요청이 만료되었습니다. 다시 시도해 주세요.';
    } elseif (!valid_date($edit_date)) {
        $edit_errors[] = '날짜가 올바르지 않습니다.';
    }

    // 입력값 검사 (권한·토큰·날짜가 맞을 때만)
    $values = [];
    foreach (($edit_errors ? [] : $EDIT_FIELDS) as $col => [$label, $min, $max, $nullable]) {
        $v = read_num($col);
        if ($v === false) {
            $edit_errors[] = "{$label}: 숫자를 입력하세요.";
        } elseif ($v === null && !$nullable) {
            $edit_errors[] = "{$label}: 값을 입력하세요.";
        } elseif ($v !== null && ($v < $min || $v > $max)) {
            $edit_errors[] = "{$label}: {$min} ~ {$max} 사이로 입력하세요.";
        }
        $values[$col] = $v;
    }
    if (!$edit_errors) {   // 기온 순서 검사
        $mn = $values['min_temp'];
        $mx = $values['max_temp'];
        $av = $values['avg_temp'];
        if (($mn !== null && $mn > $av) || ($mx !== null && $mx < $av) || ($mn !== null && $mx !== null && $mn > $mx)) {
            $edit_errors[] = '기온은 최저 ≤ 평균 ≤ 최고 순서가 되어야 합니다.';
        }
    }

    if (!$edit_errors) {
        $stmt = $conn->prepare(
            'UPDATE weather
                SET avg_temp = ?, min_temp = ?, max_temp = ?, precipitation = ?, rain_hours = ?,
                    avg_humidity = ?, avg_wind = ?, avg_cloud = ?, new_snow_cm = ?, snow_depth_cm = ?
              WHERE weather_date = ?'
        );
        $stmt->bind_param(
            'dddddddddds',
            $values['avg_temp'], $values['min_temp'], $values['max_temp'], $values['precipitation'],
            $values['rain_hours'], $values['avg_humidity'], $values['avg_wind'], $values['avg_cloud'],
            $values['new_snow_cm'], $values['snow_depth_cm'], $edit_date
        );
        try {
            $stmt->execute();
            $changed = $stmt->affected_rows;
            $stmt->close();

            // 생성 컬럼이 다시 계산된 결과를 메시지에 보여 준다
            $chk = $conn->prepare('SELECT weather_type, temp_band FROM weather WHERE weather_date = ?');
            $chk->bind_param('s', $edit_date);
            $chk->execute();
            $now = $chk->get_result()->fetch_assoc();
            $chk->close();

            $_SESSION['weather_flash'] = $changed > 0
                ? "{$edit_date} 날씨 기록을 수정했습니다. (날씨: {$now['weather_type']}, 기온 구간: {$now['temp_band']})"
                : "{$edit_date}: 바뀐 값이 없습니다.";
            header('Location: weather_manage.php?' . ($_SESSION['weather_query'] ?? ''));
            exit;
        } catch (mysqli_sql_exception $e) {
            $edit_errors[] = 'DB 저장 중 오류가 발생했습니다: ' . $e->getMessage();
        }
    }
    $edit_input = $values;
    $_GET['edit'] = $edit_date;   // 오류가 나면 수정 폼을 다시 보여 준다
}

// ---------------------------------------------------------------------
// 작성자: 정서진 — 2) 검색 조건 읽기 + 허용값 검사
// ---------------------------------------------------------------------
$searched   = isset($_GET['search']);
$date_from  = valid_date($_GET['date_from'] ?? '') ? $_GET['date_from'] : '2024-01-01';
$date_to    = valid_date($_GET['date_to'] ?? '')   ? $_GET['date_to']   : '2024-01-31';
$temp_band  = in_array($_GET['temp_band'] ?? '', $TEMP_BANDS, true) ? $_GET['temp_band'] : '';
$min_rain   = is_numeric($_GET['min_rain'] ?? '') && $_GET['min_rain'] >= 0 ? round((float)$_GET['min_rain'], 1) : '';
$sort       = array_key_exists($_GET['sort'] ?? '', $SORT_SQL) ? $_GET['sort'] : 'date_asc';
$types_sel  = $searched
    ? array_values(array_intersect($WEATHER_TYPES, (array)($_GET['wtype'] ?? [])))
    : $WEATHER_TYPES;

$date_error = '';
if ($date_from > $date_to) {
    $date_error = '시작일이 종료일보다 늦어서 두 날짜를 바꿔서 검색했습니다.';
    [$date_from, $date_to] = [$date_to, $date_from];
}

// 수정 후 같은 목록으로 돌아오도록 현재 검색 조건을 세션에 저장
$query_keep = $_GET;
unset($query_keep['edit']);
$_SESSION['weather_query'] = http_build_query($query_keep);

// ---------------------------------------------------------------------
// 작성자: 정서진 — 3) 동적 WHERE 절 + 바인딩 파라미터
// ---------------------------------------------------------------------
$where  = ['w.weather_date BETWEEN ? AND ?'];
$types  = 'ss';
$params = [$date_from, $date_to];

if (count($types_sel) === 0) {
    $where[] = '1 = 0';                       // 날씨를 하나도 안 고르면 결과 없음
} elseif (count($types_sel) < count($WEATHER_TYPES)) {
    $where[] = 'w.weather_type IN (' . implode(',', array_fill(0, count($types_sel), '?')) . ')';
    $types  .= str_repeat('s', count($types_sel));
    foreach ($types_sel as $t) {
        $params[] = $t;
    }
}
if ($temp_band !== '') {
    $where[] = 'w.temp_band = ?';
    $types  .= 's';
    $params[] = $temp_band;
}
if ($min_rain !== '') {
    $where[] = 'w.precipitation >= ?';
    $types  .= 'd';
    $params[] = $min_rain;
}
$where_sql = implode("\n   AND ", $where);

// 목록 (calendar 와 조인해서 요일·휴일도 같이 표시)
$sql = "SELECT w.*, c.day_name, c.day_type, c.holiday_name
          FROM weather w
          JOIN calendar c ON c.cal_date = w.weather_date
         WHERE {$where_sql}
         ORDER BY {$SORT_SQL[$sort]}";
$stmt = $conn->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// 검색 결과 요약 (같은 조건)
$sql = "SELECT COUNT(*) AS days, ROUND(AVG(w.avg_temp), 1) AS avg_temp,
               ROUND(SUM(w.precipitation), 1) AS rain_sum, SUM(w.weather_type IN ('비','눈')) AS wet_days
          FROM weather w
         WHERE {$where_sql}";
$stmt = $conn->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$summary = $stmt->get_result()->fetch_assoc();
$stmt->close();

// ---------------------------------------------------------------------
// 작성자: 정서진 — 4) 수정 폼에 채울 기존 값 (관리자만)
// ---------------------------------------------------------------------
$edit_row = null;
if ($is_admin && valid_date($_GET['edit'] ?? '')) {
    $stmt = $conn->prepare('SELECT * FROM weather WHERE weather_date = ?');
    $stmt->bind_param('s', $_GET['edit']);
    $stmt->execute();
    $edit_row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($edit_row && $edit_input) {
        $edit_row = array_merge($edit_row, $edit_input);   // 오류 났을 때 입력한 값 유지
    }
}

$flash = $_SESSION['weather_flash'] ?? '';
unset($_SESSION['weather_flash']);
$back_url = 'weather_manage.php?' . $_SESSION['weather_query'];
// 작성자: 정하윤 — 화면용 값 ('선택한 조건' 태그, 빠른 기간, 강수량 칩)
$BAND_TONE = ['영하' => 'sky', '0~10' => 'sky', '10~20' => 'yellow', '20~28' => 'orange', '28+' => 'red'];
$RAIN_OPTS = ['' => '전체', '0.1' => '비 온 날', '10' => '10mm 이상', '30' => '30mm 이상'];
if ($min_rain !== '' && !isset($RAIN_OPTS[(string)$min_rain])) {
    $RAIN_OPTS[(string)$min_rain] = $min_rain . 'mm 이상';      // 주소로 직접 넣은 값도 칩으로 보여주기
}
$QUICK = ['봄' => ['2024-03-01', '2024-05-31'], '여름' => ['2024-06-01', '2024-08-31'], '가을' => ['2024-09-01', '2024-11-30'],
          '겨울' => ['2024-12-01', '2024-12-31'], '1년' => ['2024-01-01', '2024-12-31']];
$period_days = (int)((strtotime($date_to) - strtotime($date_from)) / 86400) + 1;
$tags = [[str_replace('-', '.', $date_from) . ' – ' . substr(str_replace('-', '.', $date_to), 5), 'gray']];
if (count($types_sel) === count($WEATHER_TYPES)) {
    $tags[] = ['날씨 전체', 'gray'];
} else {
    foreach ($types_sel as $t) { $tags[] = [$t, ui_weather_tone($t)]; }
}
$tags[] = $temp_band !== '' ? [$temp_band . ($temp_band === '영하' ? '' : '℃'), $BAND_TONE[$temp_band]] : ['기온 전체', 'gray'];
$tags[] = $min_rain !== '' ? ['강수 ' . $min_rain . 'mm 이상', 'blue'] : ['강수량 전체', 'gray'];
?>
<main class="container">
  <div class="page-head">
    <div class="ph-text">
      <h2>날씨 관리</h2>
      <p class="lead">기간과 조건으로 일별 날씨 기록을 조회하고, 잘못된 값은 바로 수정합니다</p>
    </div>
    <span class="badge-pill <?= $is_admin ? '' : 'gray' ?>"><?= ui_icon('lock', 13) ?><?= $is_admin ? '관리자 · 수정 가능' : '조회 전용 · 수정은 관리자만' ?></span>
  </div>

  <?php if ($flash !== ''): ?><?= ui_msg('success', $flash) ?><?php endif; ?>
  <?php if ($date_error !== ''): ?><?= ui_msg('notice', $date_error) ?><?php endif; ?>
  <?php foreach ($edit_errors as $e): ?><?= ui_msg('error', $e) ?><?php endforeach; ?>

  <?php if ($edit_row): ?>
  <!-- 작성자: 정서진 — 수정 폼 (관리자만 보임) / 화면: 정하윤 -->
  <section class="panel">
    <form method="post" action="<?= h($back_url) ?>">
      <input type="hidden" name="action" value="update">
      <input type="hidden" name="csrf" value="<?= h($_SESSION['weather_csrf']) ?>">
      <input type="hidden" name="weather_date" value="<?= h($edit_row['weather_date']) ?>">
      <div class="card-head">
        <div class="ch-text"><h3><?= h($edit_row['weather_date']) ?> 수정</h3>
          <p>날씨·기온 구간은 저장하면 자동으로 다시 계산돼요</p></div>
        <?= ui_tag('현재 ' . $edit_row['weather_type'], ui_weather_tone($edit_row['weather_type'])) ?>
        <?= ui_tag('기온 구간 ' . $edit_row['temp_band'], $BAND_TONE[$edit_row['temp_band']] ?? 'gray') ?>
      </div>
      <div class="filter-grid" style="grid-template-columns:repeat(5,minmax(0,1fr))">
        <?php foreach ($EDIT_FIELDS as $col => [$label, $min, $max, $nullable]): ?>
          <label class="field"><span><?= h($label) ?></span>
            <input type="number" name="<?= $col ?>" step="0.1" min="<?= $min ?>" max="<?= $max ?>"
                   value="<?= h($edit_row[$col] ?? '') ?>" <?= $nullable ? '' : 'required' ?>>
          </label>
        <?php endforeach; ?>
      </div>
      <div class="action-bar" style="padding-left:0;margin-top:8px">
        <span class="ab-tags"></span>
        <a class="btn" href="<?= h($back_url) ?>">취소</a>
        <button type="submit" class="btn btn-primary"><?= ui_icon('check', 18) ?>수정 저장</button>
      </div>
    </form>
  </section>
  <?php endif; ?>

  <!-- 작성자: 정서진 — 검색 폼 / 화면: 정하윤 (조건과 [조회하기] 버튼을 한 패널에) -->
  <form method="get" action="weather_manage.php" class="search-panel" id="weather-search">
    <div class="filter-grid">
      <div class="filter-col">
        <details class="filter-card" open>
          <summary>기간<span class="fc-meta"><?= $period_days ?>일</span></summary>
          <div class="fc-body">
            <div class="date-range">
              <input type="date" name="date_from" id="wf" value="<?= h($date_from) ?>" min="2024-01-01" max="2024-12-31">
              <span class="tilde">~</span>
              <input type="date" name="date_to" id="wt" value="<?= h($date_to) ?>" min="2024-01-01" max="2024-12-31">
            </div>
            <p class="fc-sub">빠른 선택</p>
            <div class="chips">
              <?php foreach ($QUICK as $label => [$f, $t]): ?>
                <button type="button" class="chip <?= $f === $date_from && $t === $date_to ? 'on' : '' ?>" data-from="<?= $f ?>" data-to="<?= $t ?>"><span><?= $label ?></span></button>
              <?php endforeach; ?>
            </div>
          </div>
        </details>
      </div>

      <div class="filter-col">
        <details class="filter-card" open>
          <summary>날씨</summary>
          <div class="fc-body"><div class="chips">
            <?php foreach ($WEATHER_TYPES as $t): ?>
              <?= ui_chip('checkbox', 'wtype[]', $t, $t, in_array($t, $types_sel, true)) ?>
            <?php endforeach; ?>
          </div></div>
        </details>
        <details class="filter-card" open>
          <summary>강수량</summary>
          <div class="fc-body"><div class="chips">
            <?php foreach ($RAIN_OPTS as $v => $label): ?>
              <?= ui_chip('radio', 'min_rain', $v, $label, (string)$v === (string)$min_rain) ?>
            <?php endforeach; ?>
          </div></div>
        </details>
      </div>

      <div class="filter-col">
        <details class="filter-card" open>
          <summary>기온 구간</summary>
          <div class="fc-body"><div class="chips">
            <?= ui_chip('radio', 'temp_band', '', '전체', $temp_band === '') ?>
            <?php foreach ($TEMP_BANDS as $b): ?>
              <?= ui_chip('radio', 'temp_band', $b, $b . ($b === '영하' ? '' : '℃'), $b === $temp_band) ?>
            <?php endforeach; ?>
          </div></div>
        </details>
        <details class="filter-card" <?= $sort !== 'date_asc' ? 'open' : '' ?>>
          <summary>정렬<span class="fc-meta"><?= h($SORT_LABEL[$sort]) ?></span></summary>
          <div class="fc-body"><div class="chips">
            <?php foreach ($SORT_LABEL as $v => $label): ?>
              <?= ui_chip('radio', 'sort', $v, $label, $v === $sort) ?>
            <?php endforeach; ?>
          </div></div>
        </details>
      </div>
    </div>

    <?= ui_action_bar($tags, 'weather_manage.php', '조회하기', (int)$summary['days'] . '일', 'name="search" value="1"') ?>
  </form>

  <!-- 요약 -->
  <section class="kpis">
    <div class="kpi"><span class="k-ico"><?= ui_icon('calendar', 20) ?></span><div class="k-text"><span>조회 일수</span><strong><?= (int)$summary['days'] ?></strong><small>일</small></div></div>
    <div class="kpi"><span class="k-ico ico-orange"><?= ui_icon('thermo', 20) ?></span><div class="k-text"><span>평균 기온</span><strong><?= $summary['days'] ? h($summary['avg_temp']) : '-' ?></strong><small>℃</small></div></div>
    <div class="kpi"><span class="k-ico ico-blue"><?= ui_icon('rain', 20) ?></span><div class="k-text"><span>강수량 합계</span><strong><?= $summary['days'] ? h($summary['rain_sum']) : '-' ?></strong><small>mm</small></div></div>
    <div class="kpi"><span class="k-ico ico-sky"><?= ui_icon('drop', 20) ?></span><div class="k-text"><span>비·눈 온 날</span><strong><?= (int)$summary['wet_days'] ?></strong><small>일</small></div></div>
  </section>

  <section class="panel">
    <div class="card-head">
      <div class="ch-text"><h3>조회 결과<span class="accent"><?= (int)$summary['days'] ?>일</span></h3>
        <p><?= h(implode(' · ', array_map(function ($t) { return $t[0]; }, $tags))) ?></p></div>
      <span class="muted" style="font-size:12px"><?= $is_admin ? '행의 [수정]을 눌러 값을 바꿀 수 있어요' : '수정은 관리자만 할 수 있어요' ?></span>
    </div>
    <div class="table-wrap">
      <table class="result">
        <thead>
          <tr>
            <th>날짜</th><th>날씨</th><th>평균기온</th><th class="num">최저 / 최고</th>
            <th>강수량</th><th class="num">강수 시간</th><th>습도</th><th>풍속</th>
            <th class="num">전운량</th><th class="num">새 눈 / 쌓인 눈</th>
            <?php if ($is_admin): ?><th>관리</th><?php endif; ?>
          </tr>
        </thead>
        <tbody>
          <?php if (count($rows) === 0): ?>
            <tr><td colspan="<?= $is_admin ? 11 : 10 ?>" class="empty">조건에 맞는 날씨 기록이 없습니다.</td></tr>
          <?php else: foreach ($rows as $r): ?>
            <tr class="<?= ($edit_row && $edit_row['weather_date'] === $r['weather_date']) ? 'is-selected' : '' ?>">
              <td class="nowrap"><strong><?= h($r['weather_date']) ?></strong>
                <span class="<?= $r['day_type'] === '휴일' ? 'st-warn' : 'muted' ?>" title="<?= h($r['holiday_name'] ?? '') ?>"> <?= h(mb_substr($r['day_name'], 0, 1)) ?></span>
                <?php if ($r['holiday_name']): ?><?= ui_tag($r['holiday_name'], 'red', false) ?><?php endif; ?></td>
              <td><?= ui_tag($r['weather_type'], ui_weather_tone($r['weather_type'])) ?></td>
              <td><?= ui_tag($r['avg_temp'] . '℃', $BAND_TONE[$r['temp_band']] ?? ui_temp_tone($r['avg_temp'])) ?></td>
              <td class="num muted"><?= h($r['min_temp'] ?? '-') ?> / <?= h($r['max_temp'] ?? '-') ?></td>
              <td><?= ui_tag($r['precipitation'] . 'mm', ui_rain_tone($r['precipitation'])) ?></td>
              <td class="num muted"><?= h($r['rain_hours']) ?>h</td>
              <td><?= $r['avg_humidity'] === null ? '-' : ui_tag($r['avg_humidity'] . '%', 'gray', false) ?></td>
              <td><?= $r['avg_wind'] === null ? '-' : ui_tag($r['avg_wind'] . ' m/s', 'gray', false) ?></td>
              <td class="num muted"><?= h($r['avg_cloud'] ?? '-') ?></td>
              <td class="num muted"><?= h($r['new_snow_cm']) ?> / <?= h($r['snow_depth_cm']) ?></td>
              <?php if ($is_admin): ?>
                <td><a class="btn btn-sm" href="weather_manage.php?<?= h(http_build_query(array_merge($query_keep, ['edit' => $r['weather_date']]))) ?>">수정</a></td>
              <?php endif; ?>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </section>
</main>

<script>
// 작성자: 정하윤 — 빠른 기간 칩: 누르면 시작일·종료일 칸을 채운다 (검색은 [조회하기]로)
(function () {
  var f = document.getElementById('wf'), t = document.getElementById('wt');
  document.querySelectorAll('#weather-search [data-from]').forEach(function (b) {
    b.addEventListener('click', function () {
      f.value = b.getAttribute('data-from'); t.value = b.getAttribute('data-to');
      document.querySelectorAll('#weather-search [data-from]').forEach(function (x) { x.classList.toggle('on', x === b); });
    });
  });
})();
</script>
<?php
if (file_exists(__DIR__ . '/footer.php')) {
    require_once __DIR__ . '/footer.php';
}
