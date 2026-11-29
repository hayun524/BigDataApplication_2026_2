<?php
/**
 * aggregate.php : 복수 기준 그룹 집계 (SELECT + GROUP BY)
 * 작성자 : 유지민
 *
 * 입력 컨트롤
 *   - checkbox : 묶는 기준 (자치구, 날씨, 계절, 요일 등)
 *   - select   : 분석 지표, 집계 함수
 *   - date     : 분석 시작일, 종료일
 *   - button   : 집계, 초기화
 *
 * 묶는 기준은 2개 이상 선택하며 선택한 순서대로 GROUP BY 한다.
 * 사용자 입력 날짜와 페이지 범위는 Prepared Statement로 바인딩한다.
 * 컬럼명·SQL 식·집계 함수처럼 바인딩할 수 없는 값은
 * 서버의 화이트리스트에 등록된 값만 허용한다.
 */

$page_title = '집계';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/header.php';

function agg_h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function agg_valid_date($value, $min_date, $max_date) {
    $date = DateTime::createFromFormat('Y-m-d', (string)$value);
    return $date
        && $date->format('Y-m-d') === $value
        && $value >= $min_date
        && $value <= $max_date;
}

$data_summary = $conn->query(
    "SELECT MIN(rent_date) AS min_date,
            MAX(rent_date) AS max_date,
            COUNT(*) AS row_count,
            COUNT(DISTINCT station_id) AS station_count,
            COUNT(DISTINCT rent_date) AS day_count
       FROM rental_daily"
)->fetch_assoc();

$data_min_date = $data_summary['min_date'] ?: date('Y-m-d');
$data_max_date = $data_summary['max_date'] ?: $data_min_date;

$GROUPS = [
    'district'      => ['label' => '자치구',        'expr' => 'd.district_name'],
    'weather'       => ['label' => '날씨',          'expr' => 'w.weather_type'],
    'season'        => ['label' => '계절',          'expr' => 'c.season'],
    'weekday'       => ['label' => '요일',          'expr' => 'c.day_name'],
    'life_zone'     => ['label' => '생활권',        'expr' => 'd.life_zone'],
    'district_type' => ['label' => '지역 유형',     'expr' => 'd.district_type'],
    'day_type'      => ['label' => '평일 / 휴일',   'expr' => 'c.day_type'],
    'hangang'       => ['label' => '한강공원 여부', 'expr' => "CASE WHEN s.hangang_park IS NULL THEN '일반' ELSE '한강공원' END"],
];

$METRICS = [
    'rent_count'       => ['label' => '이용건수', 'column' => 'r.rent_count',       'unit' => '건'],
    'total_minutes'    => ['label' => '이용시간', 'column' => 'r.total_minutes',    'unit' => '분'],
    'total_distance_m' => ['label' => '이동거리', 'column' => 'r.total_distance_m', 'unit' => 'm'],
];

$FUNCTIONS = [
    'sum' => ['label' => '합계', 'sql' => 'SUM'],
    'avg' => ['label' => '평균', 'sql' => 'AVG'],
    'max' => ['label' => '최대', 'sql' => 'MAX'],
    'min' => ['label' => '최소', 'sql' => 'MIN'],
];

$SORTS = [
    'group_asc'  => ['label' => '묶는 기준 오름차순', 'sql' => null,                  'direction' => 'ASC'],
    'group_desc' => ['label' => '묶는 기준 내림차순', 'sql' => null,                  'direction' => 'DESC'],
    'value_desc' => ['label' => '집계값 높은 순',     'sql' => 'aggregate_value DESC', 'direction' => null],
    'value_asc'  => ['label' => '집계값 낮은 순',     'sql' => 'aggregate_value ASC',  'direction' => null],
    'days_desc'  => ['label' => '해당 일수 많은 순',  'sql' => 'period_days DESC',     'direction' => null],
    'days_asc'   => ['label' => '해당 일수 적은 순',  'sql' => 'period_days ASC',      'direction' => null],
];

$searched = isset($_GET['search']);
$raw_groups = $searched ? (array)($_GET['group'] ?? []) : [];
$raw_groups = array_values(array_unique(array_filter(
    $raw_groups,
    function ($key) use ($GROUPS) { return isset($GROUPS[$key]); }
)));

// JavaScript가 기록한 체크 순서를 우선 사용하되, JS가 꺼진 경우에도 정상 동작한다.
$order_text = $searched ? (string)($_GET['group_order'] ?? '') : '';
$order_keys = array_filter(explode(',', $order_text));
$selected_groups = [];
foreach ($order_keys as $key) {
    if (isset($GROUPS[$key]) && in_array($key, $raw_groups, true) && !in_array($key, $selected_groups, true)) {
        $selected_groups[] = $key;
    }
}
foreach ($raw_groups as $key) {
    if (!in_array($key, $selected_groups, true)) {
        $selected_groups[] = $key;
    }
}

$metric_key = isset($METRICS[$_GET['metric'] ?? '']) ? $_GET['metric'] : 'rent_count';
$function_key = isset($FUNCTIONS[$_GET['function'] ?? '']) ? $_GET['function'] : 'sum';
$sort_key = isset($SORTS[$_GET['sort'] ?? '']) ? $_GET['sort'] : 'group_asc';
$date_from = agg_valid_date($_GET['date_from'] ?? '', $data_min_date, $data_max_date)
    ? $_GET['date_from'] : $data_min_date;
$date_to = agg_valid_date($_GET['date_to'] ?? '', $data_min_date, $data_max_date)
    ? $_GET['date_to'] : $data_max_date;
$page = ctype_digit((string)($_GET['page'] ?? '')) ? max(1, (int)$_GET['page']) : 1;
$page_size = 20;

$errors = [];
$notice = '';
if ($searched && count($selected_groups) < 2) {
    $errors[] = '묶는 기준을 2개 이상 선택하세요.';
}
if ($date_from > $date_to) {
    [$date_from, $date_to] = [$date_to, $date_from];
    $notice = '시작일이 종료일보다 늦어 두 날짜를 바꿔 집계했습니다.';
}

$rows = [];
$total_groups = 0;
$total_pages = 1;
$metric_total = 0;

if ($searched && !$errors) {
    $select_parts = [];
    $group_parts = [];
    $group_order_parts = [];
    foreach ($selected_groups as $index => $key) {
        $alias = 'group_' . $index;
        $select_parts[] = $GROUPS[$key]['expr'] . ' AS ' . $alias;
        $group_parts[] = $GROUPS[$key]['expr'];
        $group_order_parts[] = $alias;
    }

    $joins = " FROM rental_daily r
               JOIN station s  ON s.station_id = r.station_id
               JOIN district d ON d.district_id = s.district_id
               JOIN calendar c ON c.cal_date = r.rent_date
               JOIN weather w  ON w.weather_date = r.rent_date
              WHERE r.rent_date BETWEEN ? AND ?";
    $group_sql = implode(', ', $group_parts);

    $count_sql = "SELECT COUNT(*) AS total_groups
                    FROM (SELECT 1 {$joins} GROUP BY {$group_sql}) grouped";
    $stmt = $conn->prepare($count_sql);
    $stmt->bind_param('ss', $date_from, $date_to);
    $stmt->execute();
    $total_groups = (int)$stmt->get_result()->fetch_assoc()['total_groups'];
    $stmt->close();

    $total_pages = max(1, (int)ceil($total_groups / $page_size));
    $page = min($page, $total_pages);
    $offset = ($page - 1) * $page_size;

    $aggregate_sql = $FUNCTIONS[$function_key]['sql'] . '(' . $METRICS[$metric_key]['column'] . ')';
    if ($SORTS[$sort_key]['sql'] !== null) {
        $order_sql = $SORTS[$sort_key]['sql'] . ', '
                   . implode(', ', array_map(function ($alias) {
                       return $alias . ' ASC';
                   }, $group_order_parts));
    } else {
        $direction = $SORTS[$sort_key]['direction'];
        $order_sql = implode(', ', array_map(function ($alias) use ($direction) {
            return $alias . ' ' . $direction;
        }, $group_order_parts));
    }
    $data_sql = 'SELECT ' . implode(', ', $select_parts)
              . ", COUNT(DISTINCT r.rent_date) AS period_days,
                   {$aggregate_sql} AS aggregate_value"
              . $joins
              . " GROUP BY {$group_sql}
                  ORDER BY {$order_sql}"
              . ' LIMIT ? OFFSET ?';
    $stmt = $conn->prepare($data_sql);
    $stmt->bind_param('ssii', $date_from, $date_to, $page_size, $offset);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    if ($function_key === 'sum') {
        $total_sql = 'SELECT SUM(' . $METRICS[$metric_key]['column'] . ") AS metric_total
                        FROM rental_daily r
                       WHERE r.rent_date BETWEEN ? AND ?";
        $stmt = $conn->prepare($total_sql);
        $stmt->bind_param('ss', $date_from, $date_to);
        $stmt->execute();
        $metric_total = (float)($stmt->get_result()->fetch_assoc()['metric_total'] ?? 0);
        $stmt->close();
    }
}

$selected_labels = array_map(function ($key) use ($GROUPS) {
    return $GROUPS[$key]['label'];
}, $selected_groups);
$function_label = $FUNCTIONS[$function_key]['label'];
$sort_label = $SORTS[$sort_key]['label'];
$metric_label = $METRICS[$metric_key]['label'];
$metric_unit = $METRICS[$metric_key]['unit'];

function agg_page_url($target_page) {
    $query = $_GET;
    $query['search'] = '1';
    $query['page'] = $target_page;
    return 'aggregate.php?' . http_build_query($query);
}

function agg_sort_url($target_sort) {
    $query = $_GET;
    $query['search'] = '1';
    $query['sort'] = $target_sort;
    $query['page'] = 1;
    return 'aggregate.php?' . http_build_query($query);
}
// 작성자: 정하윤 — 화면용 값 (빠른 기간, '선택한 조건' 태그)
$data_year = substr($data_min_date, 0, 4);
$QUICK = ['봄' => ["$data_year-03-01", "$data_year-05-31"], '여름' => ["$data_year-06-01", "$data_year-08-31"],
          '가을' => ["$data_year-09-01", "$data_year-11-30"], '겨울' => ["$data_year-12-01", "$data_year-12-31"],
          '1년' => [$data_min_date, $data_max_date]];
$period_days = (int)((strtotime($date_to) - strtotime($date_from)) / 86400) + 1;
$tags = [];
$tags[] = count($selected_groups) >= 2 ? [implode(' → ', $selected_labels), 'green'] : ['묶는 기준 2개 이상 필요', 'red'];
$tags[] = [$metric_label . ' · ' . $function_label, 'gray'];
$tags[] = [str_replace('-', '.', $date_from) . ' – ' . str_replace('-', '.', $date_to), 'gray'];
$tags[] = [$sort_label, 'gray'];
?>
<main class="container aggregate-page">
  <div class="page-head">
    <div class="ph-text">
      <h2>다중 기준 집계</h2>
      <p class="lead">묶는 기준을 2개 이상 고르면, 고른 순서대로 GROUP BY 해서 표로 보여줘요</p>
    </div>
  </div>

  <?php foreach ($errors as $error): ?>
    <?= ui_msg('error', $error) ?>
  <?php endforeach; ?>
  <?php if ($notice !== ''): ?><?= ui_msg('notice', $notice) ?><?php endif; ?>

  <!-- 작성자: 유지민 — 집계 조건 폼 / 화면: 정하윤 -->
  <form method="get" action="aggregate.php" class="search-panel aggregate-form" id="aggregate-form">
    <input type="hidden" name="group_order" id="group-order" value="<?= agg_h(implode(',', $selected_groups)) ?>">

    <div class="filter-grid">
      <div class="filter-col">
        <div class="filter-card">
          <div class="fc-head">묶는 기준<span class="fc-meta"><span id="selection-count"><?= count($selected_groups) ?></span>개 선택</span></div>
          <div class="fc-body">
            <p class="fc-note">누른 순서가 곧 묶는 순서예요 (배지 숫자)</p>
            <div class="chips">
              <?php foreach ($GROUPS as $key => $group):
                  $pos = array_search($key, $selected_groups, true); ?>
                <label class="chip <?= $pos !== false ? 'ordered' : '' ?>">
                  <input type="checkbox" name="group[]" value="<?= agg_h($key) ?>"
                         data-label="<?= agg_h($group['label']) ?>"
                         <?= $pos !== false ? 'checked' : '' ?>>
                  <span><?= agg_h($group['label']) ?></span><em class="order"><?= $pos !== false ? $pos + 1 : '' ?></em>
                </label>
              <?php endforeach; ?>
            </div>
            <div class="aggregate-selection <?= count($selected_groups) < 2 ? 'invalid' : '' ?>" id="selection-notice" aria-live="polite">
              <?= ui_icon('layers', 15) ?>
              <span class="aggregate-selection-path" id="selection-path">
                <?= count($selected_groups) < 2
                    ? '묶는 기준을 2개 이상 선택하세요.'
                    : agg_h(implode(' → ', $selected_labels)) ?>
              </span>
            </div>
          </div>
        </div>
      </div>

      <div class="filter-col">
        <details class="filter-card" open>
          <summary>분석 지표</summary>
          <div class="fc-body"><div class="chips">
            <?php foreach ($METRICS as $key => $metric): ?>
              <?= ui_chip('radio', 'metric', $key, $metric['label'], $key === $metric_key) ?>
            <?php endforeach; ?>
          </div></div>
        </details>
        <details class="filter-card" open>
          <summary>집계 함수</summary>
          <div class="fc-body"><div class="chips">
            <?php foreach ($FUNCTIONS as $key => $function): ?>
              <?= ui_chip('radio', 'function', $key, $function['label'] . ' ' . $function['sql'], $key === $function_key) ?>
            <?php endforeach; ?>
          </div>
          <p class="fc-note">전체 구성비는 '합계'일 때만 계산돼요</p></div>
        </details>
      </div>

      <div class="filter-col">
        <details class="filter-card" open>
          <summary>기간<span class="fc-meta"><?= $period_days ?>일</span></summary>
          <div class="fc-body">
            <div class="date-range">
              <input type="date" name="date_from" id="af" value="<?= agg_h($date_from) ?>" min="<?= agg_h($data_min_date) ?>" max="<?= agg_h($data_max_date) ?>" required>
              <span class="tilde">~</span>
              <input type="date" name="date_to" id="at" value="<?= agg_h($date_to) ?>" min="<?= agg_h($data_min_date) ?>" max="<?= agg_h($data_max_date) ?>" required>
            </div>
            <p class="fc-sub">빠른 선택</p>
            <div class="chips">
              <?php foreach ($QUICK as $label => [$f, $t]): ?>
                <button type="button" class="chip <?= $f === $date_from && $t === $date_to ? 'on' : '' ?>" data-from="<?= $f ?>" data-to="<?= $t ?>"><span><?= $label ?></span></button>
              <?php endforeach; ?>
            </div>
          </div>
        </details>
        <details class="filter-card">
          <summary>정렬<span class="fc-meta"><?= agg_h($sort_label) ?></span></summary>
          <div class="fc-body"><div class="chips">
            <?php foreach ($SORTS as $key => $sort): ?>
              <?= ui_chip('radio', 'sort', $key, $sort['label'], $key === $sort_key) ?>
            <?php endforeach; ?>
          </div></div>
        </details>
      </div>
    </div>

    <?= ui_action_bar($tags, 'aggregate.php', '집계하기', $searched && !$errors ? number_format($total_groups) . '행' : null, 'name="search" value="1"') ?>
  </form>

  <?php if ($searched && !$errors): ?>
  <section class="panel">
    <div class="card-head">
      <div class="ch-text"><h3>집계 결과<span class="accent"><?= number_format($total_groups) ?>행</span></h3>
        <p><?= agg_h(implode(' → ', $selected_labels)) ?> · <?= agg_h($metric_label) ?> <?= agg_h($function_label) ?> · <?= agg_h($date_from) ?> ~ <?= agg_h($date_to) ?></p></div>
      <span class="sql-pill">GROUP BY <?= agg_h(implode(', ', $selected_labels)) ?> · <?= agg_h($FUNCTIONS[$function_key]['sql']) ?>(<?= agg_h($metric_label) ?>)</span>
    </div>

    <?php $max_value = 0; foreach ($rows as $row) { $max_value = max($max_value, (float)$row['aggregate_value']); } ?>
    <div class="table-wrap">
      <table class="result aggregate-result">
        <thead>
          <tr>
            <?php foreach ($selected_labels as $label): ?><th><?= agg_h($label) ?></th><?php endforeach; ?>
            <th class="num">
              해당 일수
              <span class="aggregate-sort-arrows" aria-label="해당 일수 정렬">
                <a href="<?= agg_h(agg_sort_url('days_asc')) ?>" class="<?= $sort_key === 'days_asc' ? 'active' : '' ?>" title="해당 일수 오름차순">▲</a>
                <a href="<?= agg_h(agg_sort_url('days_desc')) ?>" class="<?= $sort_key === 'days_desc' ? 'active' : '' ?>" title="해당 일수 내림차순">▼</a>
              </span>
            </th>
            <th>
              <?= agg_h($metric_label) ?> <?= agg_h($function_label) ?>
              <span class="aggregate-sort-arrows" aria-label="집계값 정렬">
                <a href="<?= agg_h(agg_sort_url('value_asc')) ?>" class="<?= $sort_key === 'value_asc' ? 'active' : '' ?>" title="집계값 오름차순">▲</a>
                <a href="<?= agg_h(agg_sort_url('value_desc')) ?>" class="<?= $sort_key === 'value_desc' ? 'active' : '' ?>" title="집계값 내림차순">▼</a>
              </span>
            </th>
            <th>전체 구성비</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$rows): ?>
            <tr><td colspan="<?= count($selected_groups) + 3 ?>" class="empty">조건에 맞는 집계 결과가 없습니다.</td></tr>
          <?php else: foreach ($rows as $row):
              $value = (float)$row['aggregate_value'];
              $share = $function_key === 'sum' && $metric_total > 0 ? $value / $metric_total * 100 : null; ?>
            <tr>
              <?php foreach ($selected_groups as $index => $group_key):
                  $cell = (string)$row['group_' . $index]; ?>
                <td class="nowrap"><?= $group_key === 'weather' ? ui_tag($cell, ui_weather_tone($cell)) : ($index === 0 ? '<strong>' . agg_h($cell) . '</strong>' : agg_h($cell)) ?></td>
              <?php endforeach; ?>
              <td class="num muted"><?= number_format((int)$row['period_days']) ?>일</td>
              <td class="nowrap">
                <span class="mini-bar" style="width:160px"><i style="width:<?= $max_value > 0 ? round($value / $max_value * 100, 1) : 0 ?>%"></i></span>
                <strong><?= number_format($value, $function_key === 'avg' ? 1 : 0) ?></strong> <small class="muted"><?= agg_h($metric_unit) ?></small>
              </td>
              <td class="nowrap">
                <?php if ($share !== null): ?>
                  <span class="mini-bar"><i style="width:<?= min(100, round($share * 5, 1)) ?>%;background:#3B82F6"></i></span><?= number_format($share, 1) ?>%
                <?php else: ?><span class="muted">-</span><?php endif; ?>
              </td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>

    <div class="aggregate-table-footer">
      <span>
        <?= $total_groups === 0 ? 0 : number_format(($page - 1) * $page_size + 1) ?>–<?= number_format(min($page * $page_size, $total_groups)) ?>
        / <?= number_format($total_groups) ?>개 그룹
      </span>
      <?php if ($total_pages > 1): ?>
        <nav class="aggregate-pagination" aria-label="집계 결과 페이지">
          <?php if ($page > 1): ?><a href="<?= agg_h(agg_page_url($page - 1)) ?>" aria-label="이전 페이지">‹</a><?php endif; ?>
          <?php
          $page_start = max(1, $page - 2);
          $page_end = min($total_pages, $page + 3);
          for ($p = $page_start; $p <= $page_end; $p++):
          ?>
            <a href="<?= agg_h(agg_page_url($p)) ?>" class="<?= $p === $page ? 'active' : '' ?>" <?= $p === $page ? 'aria-current="page"' : '' ?>><?= $p ?></a>
          <?php endfor; ?>
          <?php if ($page < $total_pages): ?><a href="<?= agg_h(agg_page_url($page + 1)) ?>" aria-label="다음 페이지">›</a><?php endif; ?>
        </nav>
      <?php endif; ?>
    </div>
  </section>
  <?php endif; ?>
</main>

<script>
// 작성자: 유지민 — 묶는 기준 선택 순서 기록 / 화면 연결: 정하윤 (칩 배지 숫자, 빠른 기간)
(function () {
  var form = document.getElementById('aggregate-form');
  var boxes = Array.prototype.slice.call(form.querySelectorAll('input[name="group[]"]'));
  var orderInput = document.getElementById('group-order');
  var notice = document.getElementById('selection-notice');
  var selectionCount = document.getElementById('selection-count');
  var selectionPath = document.getElementById('selection-path');
  var order = orderInput.value ? orderInput.value.split(',') : [];

  function refreshSelection() {
    order = order.filter(function (key) {
      var box = boxes.find(function (item) { return item.value === key; });
      return box && box.checked;
    });
    boxes.forEach(function (box) {
      if (box.checked && order.indexOf(box.value) === -1) order.push(box.value);
    });
    orderInput.value = order.join(',');
    boxes.forEach(function (box) {
      var pos = order.indexOf(box.value);
      var chip = box.closest('.chip');
      chip.classList.toggle('ordered', pos !== -1);
      chip.querySelector('.order').textContent = pos === -1 ? '' : pos + 1;
    });
    var labels = order.map(function (key) {
      return boxes.find(function (box) { return box.value === key; }).dataset.label;
    });
    notice.classList.toggle('invalid', order.length < 2);
    selectionCount.textContent = order.length;
    selectionPath.textContent = order.length < 2
      ? '묶는 기준을 2개 이상 선택하세요.'
      : labels.join(' → ');
  }

  boxes.forEach(function (box) { box.addEventListener('change', refreshSelection); });
  form.addEventListener('submit', function (event) {
    refreshSelection();
    if (order.length < 2) {
      event.preventDefault();
      notice.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
  });

  var f = document.getElementById('af'), t = document.getElementById('at');
  form.querySelectorAll('[data-from]').forEach(function (b) {
    b.addEventListener('click', function () {
      f.value = b.getAttribute('data-from'); t.value = b.getAttribute('data-to');
      form.querySelectorAll('[data-from]').forEach(function (x) { x.classList.toggle('on', x === b); });
    });
  });
  refreshSelection();
})();
</script>
<?php require_once __DIR__ . '/footer.php'; ?>
