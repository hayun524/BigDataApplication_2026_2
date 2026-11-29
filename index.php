<?php
/**
 * index.php : 메인 화면 (요약 통계 + 메뉴)
 * 작성자 : 왕은서 (6. 공통·문서)
 *
 * - 사용자 입력이 없는 고정 조회만 있으므로 일반 query() 사용
 *   (사용자 입력이 들어가는 쿼리는 각 페이지에서 Prepared Statement 사용)
 * - 일별 합계 = 45개 대여소의 rent_count 를 날짜별로 더한 값
 */

$page_title = '홈';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/header.php';

// 작성자: 왕은서 — 화면 출력용 이스케이프 (다른 페이지의 h()와 이름이 겹치지 않게 별도 이름)
function idx_h($s) {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

// 작성자: 왕은서 — 한 행만 돌려주는 조회
function idx_row(mysqli $conn, $sql) {
    $res = $conn->query($sql);
    $row = $res->fetch_assoc();
    $res->free();
    return $row;
}

// 작성자: 왕은서 — 여러 행 조회
function idx_rows(mysqli $conn, $sql) {
    $res  = $conn->query($sql);
    $rows = $res->fetch_all(MYSQLI_ASSOC);
    $res->free();
    return $rows;
}

// ---------------------------------------------------------------------
// 1) 전체 요약 (기간, 대여소 수, 총 이용건수, 일평균, 1건당 평균 이용시간)
// ---------------------------------------------------------------------
$summary = idx_row($conn,
    "SELECT MIN(rent_date)                         AS first_date,
            MAX(rent_date)                         AS last_date,
            COUNT(DISTINCT station_id)             AS stations,
            COUNT(DISTINCT rent_date)              AS days,
            SUM(rent_count)                        AS total_rent,
            SUM(total_minutes) / NULLIF(SUM(rent_count), 0) AS avg_minutes
       FROM rental_daily");

$days       = (int)$summary['days'];
$total_rent = (int)$summary['total_rent'];
$daily_avg  = $days > 0 ? $total_rent / $days : 0;

// ---------------------------------------------------------------------
// 2) 가장 많이 탄 날 / 가장 적게 탄 날 (날씨 함께)
// ---------------------------------------------------------------------
$DAY_SQL =
    "SELECT r.rent_date, r.total, w.weather_type, w.avg_temp, w.precipitation, c.day_name
       FROM (SELECT rent_date, SUM(rent_count) AS total
               FROM rental_daily
              GROUP BY rent_date) r
       JOIN weather  w ON w.weather_date = r.rent_date
       JOIN calendar c ON c.cal_date     = r.rent_date
      ORDER BY r.total %s, r.rent_date
      LIMIT 1";
$best  = idx_row($conn, sprintf($DAY_SQL, 'DESC'));
$worst = idx_row($conn, sprintf($DAY_SQL, 'ASC'));

// ---------------------------------------------------------------------
// 3) 날씨별 하루 평균 이용건수 (맑음 기준 비교)
// ---------------------------------------------------------------------
$by_weather = idx_rows($conn,
    "SELECT w.weather_type,
            COUNT(*)     AS days,
            AVG(r.total) AS avg_total
       FROM (SELECT rent_date, SUM(rent_count) AS total
               FROM rental_daily
              GROUP BY rent_date) r
       JOIN weather w ON w.weather_date = r.rent_date
      GROUP BY w.weather_type
      ORDER BY FIELD(w.weather_type, '맑음', '흐림', '비', '눈')");

$weather_max = 0;
$sunny_avg   = null;
foreach ($by_weather as $w) {
    $weather_max = max($weather_max, (float)$w['avg_total']);
    if ($w['weather_type'] === '맑음') {
        $sunny_avg = (float)$w['avg_total'];
    }
}

// ---------------------------------------------------------------------
// 4) 월별 총 이용건수 + 평균기온
// ---------------------------------------------------------------------
$by_month = idx_rows($conn,
    "SELECT c.month,
            SUM(r.rent_count)          AS total,
            (SELECT AVG(w.avg_temp)
               FROM weather w
              WHERE MONTH(w.weather_date) = c.month) AS avg_temp
       FROM rental_daily r
       JOIN calendar c ON c.cal_date = r.rent_date
      GROUP BY c.month
      ORDER BY c.month");

$month_max = 0;
foreach ($by_month as $m) {
    $month_max = max($month_max, (int)$m['total']);
}

// ---------------------------------------------------------------------
// 5) 테이블별 레코드 수 (지침: 전체 1,000건 이상)
// ---------------------------------------------------------------------
$TABLES = ['district', 'station', 'calendar', 'weather', 'rental_daily', 'user_account', 'fault_report'];
$counts = [];
foreach ($TABLES as $t) {      // 테이블 이름은 위 고정 목록에서만 사용
    $counts[$t] = (int)idx_row($conn, "SELECT COUNT(*) AS n FROM `$t`")['n'];
}
$count_total = array_sum($counts);

$fmt = function ($n, $dec = 0) { return number_format((float)$n, $dec); };
// 작성자: 정하윤 — 화면용 값 (맑음 대비 비 오는 날 증감)
$rain_diff = null;
foreach ($by_weather as $w) {
    if ($w['weather_type'] === '비' && $sunny_avg) {
        $rain_diff = ((float)$w['avg_total'] / $sunny_avg - 1) * 100;
    }
}
$TABLE_LABEL = ['rental_daily' => '대여 기록', 'calendar' => '날짜', 'weather' => '날씨', 'station' => '대여소',
                'district' => '자치구', 'fault_report' => '고장 신고', 'user_account' => '사용자 계정'];
arsort($counts);
?>
<main class="container">
  <!-- 작성자: 정하윤 — 머리말 -->
  <div class="page-head">
    <div class="ph-text">
      <p class="hello">안녕하세요, <?= idx_h($_SESSION['user_name'] ?? '') ?>님</p>
      <h2>따릉이 × 서울 날씨 대시보드</h2>
      <p class="lead">
        <?= idx_h($summary['first_date']) ?> ~ <?= idx_h($summary['last_date']) ?> 서울 ASOS 일별 날씨와
        9개 자치구 <?= (int)$summary['stations'] ?>개 대여소의 일별 따릉이 이용 기록을 분석합니다.
      </p>
    </div>
  </div>

  <!-- 요약 숫자 -->
  <section class="kpis home-kpis">
    <div class="kpi hero">
      <span class="k-ico"><?= ui_icon('bike', 20) ?></span>
      <div class="k-text"><span>총 이용건수</span><strong><?= $fmt($total_rent) ?></strong><small>건</small>
        <span class="k-sub"><?= idx_h($summary['first_date']) ?> – <?= idx_h($summary['last_date']) ?> 전체</span></div>
    </div>
    <div class="kpi">
      <span class="k-ico ico-blue"><?= ui_icon('trend', 20) ?></span>
      <div class="k-text"><span>하루 평균</span><strong><?= $fmt($daily_avg) ?></strong><small>건 / 일</small>
        <span class="k-sub">대여소 <?= (int)$summary['stations'] ?>개 합산 기준</span></div>
    </div>
    <div class="kpi">
      <span class="k-ico"><?= ui_icon('clock', 20) ?></span>
      <div class="k-text"><span>1건당 평균 이용시간</span><strong><?= $fmt($summary['avg_minutes'], 1) ?></strong><small>분</small>
        <span class="k-sub">전체 이용 건 평균</span></div>
    </div>
    <div class="kpi">
      <span class="k-ico ico-yellow"><?= ui_icon('calendar', 20) ?></span>
      <div class="k-text"><span>분석 기간</span><strong><?= $days ?></strong><small>일</small>
        <span class="k-sub">대여소 <?= (int)$summary['stations'] ?>개 · 자치구 9개</span></div>
    </div>
  </section>

  <div class="row-2 mb-20">
    <!-- 월별 -->
    <section class="panel">
      <div class="card-head">
        <div class="ch-text"><h3>월별 이용량</h3><p>막대 = 총 이용건수(천 건) · 아래 = 평균기온</p></div>
        <?php
        $top_month = null;
        foreach ($by_month as $m) { if ((int)$m['total'] === $month_max) { $top_month = (int)$m['month']; } }
        if ($top_month): ?><?= ui_tag('최다 ' . $top_month . '월', 'green') ?><?php endif; ?>
      </div>
      <div class="month-chart">
        <?php foreach ($by_month as $m): $is_max = (int)$m['total'] === $month_max; ?>
          <div class="month-col <?= $is_max ? 'is-max' : '' ?>" title="<?= (int)$m['month'] ?>월 · <?= $fmt($m['total']) ?>건 · <?= $fmt($m['avg_temp'], 1) ?>℃">
            <span class="month-value"><?= $fmt($m['total'] / 1000) ?></span>
            <span class="month-bar" style="height: <?= $month_max > 0 ? round($m['total'] / $month_max * 75, 1) : 0 ?>%"></span>
            <span class="month-label"><?= (int)$m['month'] ?>월</span>
            <span class="month-temp"><?= $fmt($m['avg_temp'], 1) ?>℃</span>
          </div>
        <?php endforeach; ?>
      </div>
    </section>

    <!-- 가장 많이/적게 탄 날 -->
    <section class="panel">
      <div class="card-head"><div class="ch-text"><h3>최다 · 최소 이용일</h3><p>하루 이용건수 기준 (45개 대여소 합계)</p></div></div>
      <?php foreach (['best' => ['최다 이용일', 'green', $best], 'worst' => ['최소 이용일', 'red', $worst]] as $cls => [$label, $tone, $d]):
          if (!$d) continue; ?>
        <div class="ex-block <?= $cls ?>">
          <div><?= ui_tag($label, $tone) ?></div>
          <div class="ex-date"><?= idx_h(str_replace('-', '.', $d['rent_date'])) ?> (<?= idx_h(mb_substr($d['day_name'], 0, 1)) ?>)</div>
          <div class="ex-num"><?= $fmt($d['total']) ?> <small>건</small></div>
          <div class="ex-tags">
            <?= ui_tag($d['weather_type'], ui_weather_tone($d['weather_type'])) ?>
            <?= ui_tag($fmt($d['avg_temp'], 1) . '℃', ui_temp_tone($d['avg_temp'])) ?>
            <?= ui_tag('강수 ' . $fmt($d['precipitation'], 1) . 'mm', ui_rain_tone($d['precipitation'])) ?>
          </div>
        </div>
      <?php endforeach; ?>
    </section>
  </div>

  <div class="row-2">
    <!-- 날씨별 하루 평균 -->
    <section class="panel">
      <div class="card-head">
        <div class="ch-text"><h3>날씨별 하루 평균 이용량</h3><p>날씨 구분별 일평균 · 맑은 날과 비교</p></div>
        <?php if ($rain_diff !== null): ?><?= ui_tag('비 오는 날 ' . ($rain_diff > 0 ? '+' : '−') . $fmt(abs($rain_diff)) . '%', 'blue', false) ?><?php endif; ?>
      </div>
      <?php foreach ($by_weather as $w):
          $avg  = (float)$w['avg_total'];
          $diff = ($sunny_avg && $w['weather_type'] !== '맑음') ? ($avg / $sunny_avg - 1) * 100 : null; ?>
        <div class="bar-row">
          <span><?= ui_tag($w['weather_type'], ui_weather_tone($w['weather_type'])) ?></span>
          <span class="bar-track"><span class="w-bar t-<?= idx_h($w['weather_type']) ?>" style="width: <?= $weather_max > 0 ? round($avg / $weather_max * 100, 1) : 0 ?>%"></span></span>
          <span class="bar-value"><?= $fmt($avg) ?>건<small><?= (int)$w['days'] ?>일<?php if ($diff !== null): ?> · <span class="<?= $diff < 0 ? 'down' : 'up' ?>"><?= $diff > 0 ? '+' : '' ?><?= $fmt($diff, 1) ?>%</span><?php endif; ?></small></span>
        </div>
      <?php endforeach; ?>
    </section>

    <!-- 데이터 현황 -->
    <section class="panel">
      <div class="card-head">
        <div class="ch-text"><h3>데이터 현황</h3><p>DB 테이블별 레코드 수</p></div>
        <strong class="st-ok">총 <?= $fmt($count_total) ?>건</strong>
      </div>
      <div class="data-rows">
        <?php foreach ($counts as $t => $n): ?>
          <div class="dr"><div><?= idx_h($TABLE_LABEL[$t] ?? $t) ?><small><?= idx_h($t) ?></small></div><strong><?= $fmt($n) ?></strong></div>
        <?php endforeach; ?>
      </div>
    </section>
  </div>
</main>
<?php require_once __DIR__ . '/footer.php'; ?>
