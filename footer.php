<?php
/**
 * footer.php : 공통 하단 (각 페이지 맨 아래에서 include)
 * 작성자 : 왕은서 (6. 공통·문서) / 사이드바 UI : 정하윤
 *
 * header.php 가 연 사이드바 틀(.app, .app-main)을 여기서 닫는다.
 */
?>
    <footer class="site-footer">
      Big Data Application 2026-2 · team06 식스센스 ·
      데이터: 서울 열린데이터광장(따릉이), 기상자료개방포털(ASOS 서울) · 2024년
    </footer>
  </div><!-- /.app-main -->
</div><!-- /.app -->
<script>
// 작성자: 정하윤 — 사이드바 접기/펴기 (브라우저에 상태 기억, 저장이 안 되는 환경이면 그냥 넘어감)
(function () {
  var app = document.getElementById('app');
  var btn = document.getElementById('sb-toggle');
  if (!app || !btn) return;
  if (document.documentElement.classList.contains('sb-pre-collapsed')) app.classList.add('collapsed');
  btn.addEventListener('click', function () {
    var small = window.matchMedia('(max-width: 900px)').matches;
    if (small) {
      app.classList.toggle('expanded');
      return;
    }
    var on = app.classList.toggle('collapsed');
    try { localStorage.setItem('sbCollapsed', on ? '1' : '0'); } catch (e) {}
  });
})();
</script>
</body>
</html>
