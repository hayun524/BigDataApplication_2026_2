<?php
/**
 * ui.php : 화면 공통 부품 (아이콘, 태그, 칩, 버튼)
 * 작성자 : 정하윤 (UI 리디자인)
 *
 * - header.php 에서 한 번 불러온다. 함수 이름은 모두 ui_ 로 시작해서 각 페이지의 함수와 겹치지 않게 했다.
 * - 화면 모양만 담당한다. 폼의 name/value, 쿼리, 세션 처리는 각 페이지 그대로다.
 * - 칩(ui_chip)은 실제 checkbox/radio 를 감싼 label 이라 폼 전송 값은 예전과 같다.
 */

// 작성자: 정하윤 — 출력용 이스케이프
function ui_e($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

// 작성자: 정하윤 — 선 아이콘 (stroke = currentColor 라서 글자색을 따라감)
function ui_icon($name, $size = 20)
{
    static $P = [
        'home'     => '<path d="M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/>',
        'search'   => '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
        'pin'      => '<path d="M12 21s7-6.2 7-12a7 7 0 0 0-14 0c0 5.8 7 12 7 12z"/><circle cx="12" cy="9" r="2.5"/>',
        'cloud'    => '<path d="M7 18a4.5 4.5 0 1 1 .9-8.9A6 6 0 0 1 19.5 11 3.5 3.5 0 0 1 18 18z"/>',
        'wrench'   => '<path d="M14.7 6.3a4 4 0 0 0-5.4 5.4L3 18l3 3 6.3-6.3a4 4 0 0 0 5.4-5.4l-2.5 2.5-2.5-.5-.5-2.5z"/>',
        'grid'     => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
        'layers'   => '<path d="m12 3 9 5-9 5-9-5z"/><path d="m3 13 9 5 9-5"/>',
        'rank'     => '<path d="M5 21V11M12 21V4M19 21v-7"/>',
        'trend'    => '<path d="m3 17 6-6 4 4 8-8"/><path d="M15 7h6v6"/>',
        'clock'    => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'logout'   => '<path d="M15 4h4a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1h-4"/><path d="M10 17l5-5-5-5M15 12H4"/>',
        'panel'    => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M9 4v16"/>',
        'chevD'    => '<path d="m6 9 6 6 6-6"/>',
        'chevR'    => '<path d="m9 6 6 6-6 6"/>',
        'filter'   => '<path d="M4 5h16l-6 8v5l-4 2v-7z"/>',
        'rotate'   => '<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/>',
        'check'    => '<path d="m5 12 5 5 9-10"/>',
        'x'        => '<path d="M18 6 6 18M6 6l12 12"/>',
        'info'     => '<circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/>',
        'alert'    => '<path d="M12 3 2 20h20z"/><path d="M12 10v4M12 17h.01"/>',
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
        'bike'     => '<circle cx="6" cy="16" r="3.5"/><circle cx="18" cy="16" r="3.5"/><path d="M6 16l4-8h5l3 8M8 8h3M12 16l3-8"/>',
        'thermo'   => '<path d="M14 14.8V5a2 2 0 0 0-4 0v9.8a4 4 0 1 0 4 0z"/>',
        'rain'     => '<path d="M7 15a4.5 4.5 0 1 1 .9-8.9A6 6 0 0 1 19.5 8 3.5 3.5 0 0 1 18 15z"/><path d="M8 18l-1 3M12 18l-1 3M16 18l-1 3"/>',
        'drop'     => '<path d="M12 3s6 6.5 6 11a6 6 0 0 1-12 0c0-4.5 6-11 6-11z"/>',
        'lock'     => '<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
        'plus'     => '<path d="M12 5v14M5 12h14"/>',
        'up'       => '<path d="M12 19V5M6 11l6-6 6 6"/>',
        'sum'      => '<path d="M18 4H6l6 8-6 8h12"/>',
        'undo'     => '<path d="M9 14 4 9l5-5"/><path d="M4 9h11a5 5 0 0 1 0 10h-3"/>',
        'db'       => '<ellipse cx="12" cy="6" rx="8" ry="3"/><path d="M4 6v12c0 1.7 3.6 3 8 3s8-1.3 8-3V6M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/>',
    ];
    $s = (int)$size;
    return '<svg class="ico" width="' . $s . '" height="' . $s . '" viewBox="0 0 24 24" fill="none" stroke="currentColor"'
         . ' stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
         . ($P[$name] ?? '') . '</svg>';
}

// 작성자: 정하윤 — 색 태그. tone: green blue yellow orange red sky purple gray
function ui_tag($text, $tone = 'gray', $dot = true)
{
    return '<span class="tag t-' . ui_e($tone) . ($dot ? ' dot' : '') . '">' . ui_e($text) . '</span>';
}

// 작성자: 정하윤 — 값에 맞는 태그 색 고르기
function ui_weather_tone($w)
{
    return ['맑음' => 'yellow', '흐림' => 'gray', '비' => 'blue', '눈' => 'sky'][$w] ?? 'gray';
}
function ui_temp_tone($t)
{
    if ($t === null || $t === '') return 'gray';
    $t = (float)$t;
    return $t >= 30 ? 'red' : ($t >= 20 ? 'orange' : ($t >= 10 ? 'yellow' : 'sky'));
}
function ui_rain_tone($mm)
{
    $mm = (float)$mm;
    return $mm >= 30 ? 'purple' : ($mm >= 10 ? 'blue' : ($mm > 0 ? 'sky' : 'gray'));
}
function ui_status_tone($s)
{
    return ['정상' => 'green', '점검중' => 'orange', '접수' => 'yellow', '처리중' => 'blue', '완료' => 'green'][$s] ?? 'gray';
}

// 작성자: 정하윤 — 둥근 칩 (checkbox/radio 를 그대로 감싼다)
//   $count 를 주면 오른쪽에 개수 배지를 붙인다. $attrs 는 input 에 붙일 추가 속성(이미 이스케이프된 문자열)
function ui_chip($type, $name, $value, $label, $checked, $count = null, $attrs = '')
{
    return '<label class="chip"><input type="' . ($type === 'radio' ? 'radio' : 'checkbox') . '" name="' . ui_e($name)
         . '" value="' . ui_e($value) . '"' . ($checked ? ' checked' : '') . ($attrs !== '' ? ' ' . $attrs : '') . '>'
         . '<span>' . ui_e($label) . '</span>'
         . ($count !== null ? '<em class="cnt">' . ui_e($count) . '</em>' : '')
         . '</label>';
}

// 작성자: 정하윤 — 세그먼트 (2~4개 중 하나 고르는 radio)
function ui_segment($name, array $options, $current, $attrs = '')
{
    $html = '<div class="segmented">';
    foreach ($options as $value => $label) {
        $html .= '<label><input type="radio" name="' . ui_e($name) . '" value="' . ui_e($value) . '"'
               . ((string)$value === (string)$current ? ' checked' : '') . ($attrs !== '' ? ' ' . $attrs : '') . '>'
               . '<span>' . ui_e($label) . '</span></label>';
    }
    return $html . '</div>';
}

// 작성자: 정하윤 — 결과 메시지 (msg error / notice / success)
function ui_msg($type, $text)
{
    $icon = $type === 'error' ? 'alert' : ($type === 'success' || $type === 'ok' ? 'check' : 'info');
    return '<p class="msg ' . ui_e($type) . '">' . ui_icon($icon, 18) . '<span>' . ui_e($text) . '</span></p>';
}

// 작성자: 정하윤 — 검색 패널 아래 '선택한 조건' 줄 (태그 + 초기화 + 실행 버튼)
//   $tags = [[글자, 색], ...], $reset_url = 초기화 주소, $submit = 버튼 글자, $count = 버튼 옆 배지
function ui_action_bar(array $tags, $reset_url, $submit, $count = null, $submit_attrs = '')
{
    $html = '<div class="action-bar"><span class="ab-label">' . ui_icon('filter', 16) . '선택한 조건</span><span class="ab-tags">';
    foreach ($tags as $t) {
        $html .= ui_tag($t[0], $t[1] ?? 'gray', ($t[1] ?? 'gray') !== 'gray');
    }
    $html .= '</span>';
    if ($reset_url !== null) {
        $html .= '<a class="btn btn-ghost" href="' . ui_e($reset_url) . '">' . ui_icon('rotate', 16) . '초기화</a>';
    }
    $html .= '<button type="submit" class="btn btn-primary"' . ($submit_attrs !== '' ? ' ' . $submit_attrs : '') . '>'
           . ui_icon('search', 18) . ui_e($submit)
           . ($count !== null ? '<span class="cnt">' . ui_e($count) . '</span>' : '') . '</button></div>';
    return $html;
}
