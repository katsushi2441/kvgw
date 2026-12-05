<?php
/**
 * Kurage Vibe Groupware — AI の窓口（?api=mcp・読むだけ・2026-12-05）。
 * kvgwc.php が設定と Core を読んだ直後に、?api=mcp のときだけ読み込む。手元の PC の kvgw_mcp.php（ブリッジ）が HTTPS で呼ぶ。
 *
 * 合言葉ごとに「どの社員として読むか」を決める。AI はその社員が画面で見られるものだけを読む
 * （メッセージは差出人と宛先だけ・掲示はカテゴリの見える範囲・ワークフローは申請者と承認者など。権限の判定は画面と同じ kvgw_*_can()）。
 * 書き込み（送信・掲示・予約・承認・ToDo の追加や完了）はできない。呼び出しは kvgw_data の gw_api_log に残る。
 *
 * kvgwc_config.php:
 *   function kvgw_api_tokens() { return array('（php -r "echo bin2hex(random_bytes(32));" の文字列）' => 'その社員のメールかログインID'); }
 *   未定義・空なら窓口は閉じている（404）。
 */
if (!defined('KVGWC_DATA_DIR') && !function_exists('kv_load')) { http_response_code(404); exit; }

function kvgw_api_out($ok, $payload, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($ok ? array('ok' => true, 'result' => $payload) : array('ok' => false, 'error' => $payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function kvgw_api_user_for($key) {
    $u = kv_user_by_email($key);
    if ($u) { return $u; }
    foreach (kv_users() as $x) {
        if (isset($x['login_id']) && $x['login_id'] !== '' && strcasecmp($x['login_id'], $key) === 0) { return kv_user_compose($x); }
    }
    return null;
}

function kvgw_api_cut($s, $n) { $s = (string)$s; return mb_strlen($s, 'UTF-8') > $n ? mb_substr($s, 0, $n, 'UTF-8') . '…' : $s; }

function kvgw_api_run() {
    $tokens = function_exists('kvgw_api_tokens') ? (array)kvgw_api_tokens() : array();
    if (!$tokens) { http_response_code(404); exit; }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { kvgw_api_out(false, 'POST で呼んでください', 405); }
    $given = isset($_SERVER['HTTP_X_KVGW_TOKEN']) ? (string)$_SERVER['HTTP_X_KVGW_TOKEN'] : '';
    $who = '';
    foreach ($tokens as $t => $k) { if ($given !== '' && strlen((string)$t) >= 32 && hash_equals((string)$t, $given)) { $who = (string)$k; } }
    if ($who === '') { usleep(300000); kvgw_api_out(false, '合言葉が違います', 401); }
    $user = kvgw_api_user_for($who);
    if (!$user || empty($user['active'])) { kvgw_api_out(false, '合言葉に結びついた社員が見つからないか、在籍していません', 403); }
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) { kvgw_api_out(false, 'JSON で送ってください', 400); }
    $cmd = (string)(isset($in['cmd']) ? $in['cmd'] : '');
    $a = isset($in['args']) && is_array($in['args']) ? $in['args'] : array();
    $q = isset($a['q']) ? (string)$a['q'] : '';
    $lim = max(1, min(100, (int)(isset($a['limit']) ? $a['limit'] : 30)));
    $agent = kvgw_api_cut(isset($in['agent']) ? $in['agent'] : 'AI', 40);
    $res = null;
    switch ($cmd) {
        case 'me':
            $res = array('name' => $user['name'], 'dept' => $user['dept'], 'role' => $user['role'], 'today' => kvgw_today());
            break;
        case 'messages':
            $folder = in_array(isset($a['folder']) ? $a['folder'] : '', array('inbox', 'sent'), true) ? $a['folder'] : 'inbox';
            $res = array();
            foreach (array_slice(kvgw_msg_list($user, $folder, $q), 0, $lim) as $m) {
                $res[] = array('id' => $m['id'], 'subject' => $m['subject'], 'from' => $m['from_name'], 'last' => $m['last'], 'unread' => !empty($m['_unread']),
                               'comments' => count($m['comments']), 'body' => kvgw_api_cut($m['body'], 200));
            }
            break;
        case 'message':
            $m = kvgw_msg_find(isset($a['id']) ? (string)$a['id'] : '');
            if (!$m || !empty($m['draft']) || !kvgw_msg_can($user, $m, 'read')) { kvgw_api_out(false, 'そのメッセージは見つからないか、読めません', 404); }
            $res = array('id' => $m['id'], 'subject' => $m['subject'], 'from' => $m['from_name'], 'to' => array_map('kvgw_person_name', (array)$m['to']), 'body' => $m['body'],
                         'comments' => array_map(function ($c) { return array('by' => $c['by_name'], 'at' => isset($c['at']) ? $c['at'] : '', 'body' => $c['body']); }, $m['comments']));
            break;
        case 'bulletins':
            $res = array();
            foreach (array_slice(kvgw_bbs_list($user, 'now', '', $q), 0, $lim) as $b) {
                $res[] = array('id' => $b['id'], 'title' => $b['title'], 'from' => $b['from_name'], 'start' => $b['start'], 'updated' => $b['updated'],
                               'unread' => !empty($b['_unread']), 'body' => kvgw_api_cut($b['body'], 400), 'comments' => count($b['comments']));
            }
            break;
        case 'todos':
            $f = in_array(isset($a['filter']) ? $a['filter'] : '', array('open', 'asked', 'done'), true) ? $a['filter'] : 'open';
            $pr = kvgw_todo_priorities(); $res = array();
            foreach (array_slice(kvgw_todo_list($user, $f, ''), 0, $lim) as $t) {
                $res[] = array('title' => $t['title'], 'due' => $t['due'], 'priority' => isset($pr[$t['priority']]) ? $pr[$t['priority']] : '', 'to' => $t['to_name'],
                               'category' => $t['category'], 'done' => !empty($t['done']), 'memo' => kvgw_api_cut($t['memo'], 200));
            }
            break;
        case 'reservations':
            $from = isset($a['from']) && kvgw_date_ok($a['from']) ? $a['from'] : kvgw_today();
            $to = isset($a['to']) && kvgw_date_ok($a['to']) ? $a['to'] : $from;
            if (!kvgw_fac_can($user, 'read')) { kvgw_api_out(false, '施設予約は読めません', 403); }
            $names = array(); foreach (kvgw_fac_all() as $f) { $names[$f['id']] = $f['name']; }
            $res = array();
            foreach (kvgw_res_all() as $r) {
                if ($r['date'] < $from || $r['date'] > $to) { continue; }
                $res[] = array('facility' => isset($names[$r['facility']]) ? $names[$r['facility']] : $r['facility'], 'date' => $r['date'], 'start' => $r['start'], 'end' => $r['end'],
                               'title' => $r['title'], 'by' => $r['by_name']);
            }
            usort($res, function ($x, $y) { return strcmp($x['date'] . $x['start'], $y['date'] . $y['start']); });
            $res = array_slice($res, 0, 200);
            break;
        case 'workflow':
            $v = in_array(isset($a['view']) ? $a['view'] : '', array('todo', 'mine', 'done'), true) ? $a['view'] : 'todo';
            $res = array();
            foreach (array_slice(kvgw_wf_list($user, $v, $q), 0, $lim) as $r) {
                $res[] = array('no' => (int)$r['no'], 'title' => $r['title'], 'form' => $r['form_name'], 'from' => $r['from_name'], 'status' => $r['status'],
                               'updated' => isset($r['updated']) ? $r['updated'] : '');
            }
            break;
        default:
            kvgw_api_out(false, 'その操作はありません: ' . $cmd, 400);
    }
    @kv_update('gw_api_log', 'log', function (&$log) use ($user, $cmd, $agent) {
        $log[] = array('at' => date('Y-m-d H:i:s'), 'user' => $user['id'], 'name' => $user['name'], 'cmd' => $cmd, 'agent' => $agent);
        if (count($log) > 2000) { $log = array_slice($log, -2000); }
    });
    kvgw_api_out(true, $res);
}
kvgw_api_run();
