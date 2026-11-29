<?php

/**
 * header.php : 공통 헤더 (로그인 확인 + 왼쪽 사이드바)
 * 작성자 : 왕은서 (6. 공통·문서) / 사이드바 UI : 정하윤
 *
 * - config.php 다음에 include 한다. 이 파일보다 먼저 HTML을 출력하면 안 된다.
 *   (로그인 안 했을 때 login.php로 보내는 header() 리다이렉트가 있기 때문)
 * - 페이지 제목을 바꾸려면 include 전에 $page_title = '대여소 검색'; 처럼 지정
 * - 각 페이지 본문은 <main class="container"> ... </main> 으로 감싸고,
 *   맨 아래에서 footer.php 를 include 한다. (사이드바·본문 틀은 header/footer 가 열고 닫는다)
 * - 함수 이름 h() 는 각 페이지에서 쓰고 있으므로 여기서는 정의하지 않는다.
 *   화면 부품 함수는 ui.php 에 ui_ 이름으로 있다.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/ui.php';

// 작성자: 정하윤 — 출력 버퍼 켜기
// 사이드바 HTML이 길어서, 각 페이지가 이 파일 다음에 하는 header('Location: ...') 리다이렉트
// (신고 접수·대여소 수정·날씨 수정 후 이동)가 '이미 출력됨' 오류로 막히지 않게 페이지 전체를 버퍼에 모았다가 보낸다.
// if (ob_get_level() === 0) {
// ob_start(); }

ob_start();

// ---------------------------------------------------------------------
// 작성자: 왕은서 — 로그인 확인 (세션에 user_id 가 없으면 로그인 화면으로)
//   돌아올 페이지 이름은 세션에 저장해 두고, 로그인 후 그 페이지로 보낸다.
// ---------------------------------------------------------------------
$current_page = basename($_SERVER['PHP_SELF']);

if (empty($_SESSION['user_id'])) {
  $_SESSION['return_to'] = $current_page;
  header('Location: login.php');
  exit;
}

// ---------------------------------------------------------------------
// 작성자: 왕은서 — 메뉴 목록 (파일명 => [메뉴 이름, 짧은 설명])
//   아직 없는 파일은 회색으로 표시만 하고 링크는 걸지 않는다.
//   담당자 이름은 화면에 표시하지 않는다 (팀 합의: 보고서·PPT에만 표기, 코드에는 작성자 주석)
// ---------------------------------------------------------------------
$MENU = [
  'index.php'          => ['홈',             '요약 통계'],
  'station_list.php'   => ['대여소 검색',    '대여소 검색'],
  'weather_manage.php' => ['날씨 관리',      '날씨 조회·수정'],
  'aggregate.php'      => ['다중 집계',      '조건별 다중 그룹 집계'],
  'rollup.php'         => ['롤업 · 드릴다운', '롤업·드릴다운'],
  'ranking.php'        => ['대여소 랭킹',    '대여소 순위'],
  'window.php'         => ['추세 분석',      '이동평균·추세'],
  'station_form.php'   => ['대여소 관리',    '대여소 등록·수정·삭제'],
  'report.php'         => ['고장 신고',      '고장 신고 접수·처리'],
];

// 작성자: 정하윤 — 사이드바 묶음과 아이콘
//   '운영' = 권한(관리자/사용자)에 따라 할 수 있는 일이 달라지는 메뉴
$MENU_GROUPS = [
  '메인'        => ['index.php' => 'home'],
  '데이터 관리' => ['station_list.php' => 'search', 'weather_manage.php' => 'cloud'],
  '분석'        => ['aggregate.php' => 'grid', 'rollup.php' => 'layers', 'ranking.php' => 'rank', 'window.php' => 'trend'],
  '운영'        => ['station_form.php' => 'pin', 'report.php' => 'wrench'],
];

// ---------------------------------------------------------------------
// 작성자: 왕은서 — 최근 본 페이지 기록 (PHP 세션, 지침 2-(6))
//   메뉴에 있는 페이지를 열 때마다 세션에 [페이지, 시각]을 저장한다.
//   같은 페이지는 맨 앞으로 옮기고 최대 5개까지만 남긴다. 홈(index.php)은 제외
// ---------------------------------------------------------------------
if (isset($MENU[$current_page]) && $current_page !== 'index.php') {
  $recent = [];
  foreach ($_SESSION['recent_pages'] ?? [] as $r) {
    if ($r['page'] !== $current_page) {
      $recent[] = $r;
    }
  }
  array_unshift($recent, ['page' => $current_page, 'at' => date('H:i')]);
  $_SESSION['recent_pages'] = array_slice($recent, 0, 5);
}

$page_title = $page_title ?? ($MENU[$current_page][0] ?? '따릉이 × 날씨');
$user_name  = htmlspecialchars($_SESSION['user_name'] ?? '', ENT_QUOTES, 'UTF-8');
$is_admin   = ($_SESSION['role'] ?? '') === 'admin';
$login_time = isset($_SESSION['login_at']) ? substr($_SESSION['login_at'], 11, 5) : '';

// 작성자: 정하윤 — 사이드바 '고장 신고' 배지: 처리 안 된 신고 수 (사용자 입력 없는 고정 조회)
$open_reports = 0;
try {
  $res = $conn->query("SELECT COUNT(*) AS n FROM fault_report WHERE process_status <> '완료'");
  $open_reports = (int)$res->fetch_assoc()['n'];
  $res->free();
} catch (mysqli_sql_exception $e) {
  $open_reports = 0;   // 테이블이 아직 없을 때도 화면은 뜨게
}
?>
<!DOCTYPE html>
<html lang="ko">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= htmlspecialchars($page_title, ENT_QUOTES, 'UTF-8') ?> · 따릉이 인사이트</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Noto+Sans+KR:wght@400;500;700&display=swap">
  <link rel="stylesheet" href="assets/css/style.css">
  <script>
    // 작성자: 정하윤 — 사이드바 접힘 상태를 그리기 전에 적용 (깜빡임 방지)
    try {
      if (localStorage.getItem('sbCollapsed') === '1') document.documentElement.classList.add('sb-pre-collapsed');
    } catch (e) {}
  </script>
</head>

<body>
  <div class="app" id="app">
    <aside class="sidebar" aria-label="메뉴">
      <div class="sb-top">
        <div class="sb-brand">
          <a class="sb-logo" href="index.php"><img src="assets/img/logo-mark.png" alt="따릉이"></a>
          <a class="sb-title" href="index.php"><strong>따릉이 인사이트</strong><small>Seoul Bike × Weather</small></a>
          <button type="button" class="sb-toggle" id="sb-toggle" aria-label="사이드바 접기/펴기"
            title="사이드바 접기/펴기"><?= ui_icon('panel', 20) ?></button>
        </div>

        <nav>
          <?php foreach ($MENU_GROUPS as $group => $items): ?>
            <div class="sb-group">
              <p class="sb-label"><span><?= $group ?></span></p>
              <?php foreach ($items as $file => $icon):
                $label = $MENU[$file][0]; ?>
                <?php if (file_exists(__DIR__ . '/' . $file)): ?>
                  <a href="<?= $file ?>" class="sb-item <?= $file === $current_page ? 'active' : '' ?>"
                    title="<?= ui_e($label) ?>">
                    <?= ui_icon($icon, 20) ?><span class="sb-text"><?= ui_e($label) ?></span>
                    <?php if ($file === 'report.php' && $open_reports > 0): ?><span class="sb-badge"
                        title="처리 안 된 신고"><?= $open_reports ?></span><?php endif; ?>
                  </a>
                <?php else: ?>
                  <span class="sb-item todo" title="준비 중"><?= ui_icon($icon, 20) ?><span
                      class="sb-text"><?= ui_e($label) ?></span></span>
                <?php endif; ?>
              <?php endforeach; ?>
            </div>
          <?php endforeach; ?>

          <!-- 작성자: 정하윤 — 최근 본 페이지 (세션 recent_pages, 지침 2-(6)) -->
          <div class="sb-group sb-recent">
            <p class="sb-label"><?= ui_icon('clock', 13) ?><span>최근 본 페이지</span></p>
            <?php
            $shown = 0;
            foreach ($_SESSION['recent_pages'] ?? [] as $r):
              if (!isset($MENU[$r['page']]) || $shown >= 4) continue;
              $shown++; ?>
              <a
                href="<?= ui_e($r['page']) ?>"><span><?= ui_e($MENU[$r['page']][0]) ?></span><small><?= ui_e($r['at']) ?></small></a>
            <?php endforeach; ?>
            <?php if ($shown === 0): ?><p class="sb-empty">아직 없어요</p><?php endif; ?>
          </div>
        </nav>
      </div>

      <!-- 작성자: 정하윤 — 내 프로필 + 세션 정보 -->
      <div class="sb-profile">
        <span class="avatar"
          title="<?= $user_name ?>"><?= ui_e(mb_substr($_SESSION['user_name'] ?? '?', 0, 1)) ?></span>
        <div class="sb-who">
          <strong><?= $user_name ?></strong><span
            class="role <?= $is_admin ? 'admin' : 'user' ?>"><?= $is_admin ? '관리자' : '사용자' ?></span>
          <span class="sb-session">세션 활성<?= $login_time !== '' ? ' · ' . $login_time . ' 로그인' : '' ?></span>
        </div>
        <a class="sb-logout" href="logout.php" title="로그아웃" aria-label="로그아웃"><?= ui_icon('logout', 18) ?></a>
      </div>
    </aside>

    <div class="app-main">