<?php
/**
 * Kurage Vibe Groupware — MCP サーバー（手元の PC に置くブリッジ・1ファイル・依存ライブラリなし・2026-12-05）。
 *
 * サーバーに置いた kvgwc.php の AI の窓口（?api=mcp）を、HTTPS 越しに Claude Code / Claude Desktop / Codex などの AI につなぐ。
 * AI は、合言葉に結びついた社員が画面で見られるものだけを読む：メッセージ・掲示・ToDo・施設予約・ワークフロー。
 * 送信・掲示・予約・承認・ToDo の追加や完了はできない。呼び出しはサーバーの kvgwc_data/gw_api_log に残る。
 *
 * サーバー側の準備: kvgwc_config.php に合言葉と社員を入れる（未定義・空なら窓口は閉じている）
 *   function kvgw_api_tokens() { return array('（php -r "echo bin2hex(random_bytes(32));" で作った文字列）' => 'その社員のメールか社員番号'); }
 *
 * 手元の PC での登録（Claude Code）:
 *   claude mcp add kvgw \
 *     -e KVGW_URL=https://example.co.jp/gw/kvgwc.php \
 *     -e KVGW_TOKEN=（サーバーに入れた合言葉） \
 *     -- php /path/to/kvgw_mcp.php
 *
 * AI の名前を記録に残すとき: KVGW_AGENT=Claude
 * プロトコル: MCP stdio transport（JSON-RPC 2.0・1行1メッセージ）。
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$URL = getenv('KVGW_URL') ?: '';
$TOKEN = getenv('KVGW_TOKEN') ?: '';
$AGENT = getenv('KVGW_AGENT') ?: 'AI';

if ($URL === '' || $TOKEN === '') {
    fwrite(STDERR, "KVGW_URL と KVGW_TOKEN を環境変数で渡してください。\n例: claude mcp add kvgw -e KVGW_URL=https://example.co.jp/gw/kvgwc.php -e KVGW_TOKEN=xxxx -- php " . __FILE__ . "\n");
    exit(1);
}
if (stripos($URL, 'https://') !== 0 && stripos($URL, 'http://127.0.0.1') !== 0 && stripos($URL, 'http://localhost') !== 0) {
    fwrite(STDERR, "KVGW_URL は https:// で指定してください（合言葉が平文で流れるため）。\n");
    exit(1);
}

function kvgw_bridge_api($cmd, $args)
{
    $ch = curl_init($GLOBALS['URL'] . (strpos($GLOBALS['URL'], '?') === false ? '?' : '&') . 'api=mcp');
    curl_setopt_array($ch, array(
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(array('cmd' => $cmd, 'args' => $args ? $args : new stdClass(), 'agent' => $GLOBALS['AGENT']), JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => array('Content-Type: application/json', 'X-KVGW-Token: ' . $GLOBALS['TOKEN']),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false,
    ));
    $body = curl_exec($ch); $err = curl_error($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($body === false) { return array(false, 'サーバーにつながりません: ' . $err); }
    $j = json_decode((string)$body, true);
    if (!is_array($j)) { return array(false, 'API の応答が JSON ではありません（HTTP ' . $code . '）。KVGW_URL が kvgwc.php を指しているか、設定に kvgw_api_tokens() があるかを確かめてください。'); }
    if (empty($j['ok'])) { return array(false, isset($j['error']) ? (string)$j['error'] : 'エラー（HTTP ' . $code . '）'); }
    return array(true, json_encode($j['result'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}

function kvgw_schema($props, $req = array()) { return array('type' => 'object', 'properties' => $props ? $props : new stdClass(), 'required' => $req); }
function kvgw_s($d) { return array('type' => 'string', 'description' => $d); }
$LIM = array('type' => 'integer', 'description' => '件数（既定30・最大100）');
$TOOLS = array(
    array('name' => 'gw_me', 'description' => 'この窓口がどの社員として読んでいるか（名前・部署・役割）と今日の日付。', 'inputSchema' => kvgw_schema(array())),
    array('name' => 'gw_messages', 'description' => 'メッセージの一覧（件名・差出人・最終更新・未読か・コメント数・本文の頭200字）。差出人と宛先になっているものだけ。', 'inputSchema' => kvgw_schema(array('folder' => kvgw_s('inbox（受信・既定）か sent（送信済み）'), 'q' => kvgw_s('件名・本文の絞り込み語（任意）'), 'limit' => $LIM))),
    array('name' => 'gw_message', 'description' => 'メッセージ1件の全文とコメント。読めないものはエラー。', 'inputSchema' => kvgw_schema(array('id' => kvgw_s('gw_messages の id')), array('id'))),
    array('name' => 'gw_bulletins', 'description' => 'いま掲示中の掲示板（題名・差出人・掲示日・未読か・本文の頭400字）。見える範囲のカテゴリだけ。', 'inputSchema' => kvgw_schema(array('q' => kvgw_s('絞り込み語（任意）'), 'limit' => $LIM))),
    array('name' => 'gw_todos', 'description' => 'ToDo（題名・期限・優先度・担当・分類）。', 'inputSchema' => kvgw_schema(array('filter' => kvgw_s('open（自分の未完了・既定）・asked（人に頼んだもの）・done（完了）'), 'limit' => $LIM))),
    array('name' => 'gw_reservations', 'description' => '施設予約（会議室・社用車など）を期間で。施設名・日付・時間・用件・予約した人。', 'inputSchema' => kvgw_schema(array('from' => kvgw_s('はじめの日 YYYY-MM-DD（既定は今日）'), 'to' => kvgw_s('おわりの日 YYYY-MM-DD（既定は from と同じ）')))),
    array('name' => 'gw_workflow', 'description' => 'ワークフロー（稟議・申請）の一覧。番号・題名・様式・申請者・状態。', 'inputSchema' => kvgw_schema(array('view' => kvgw_s('todo（自分の承認待ち・既定）・mine（自分の申請）・done（済み）'), 'q' => kvgw_s('絞り込み語（任意）'), 'limit' => $LIM))),
);
$MAP = array('gw_me' => 'me', 'gw_messages' => 'messages', 'gw_message' => 'message', 'gw_bulletins' => 'bulletins', 'gw_todos' => 'todos', 'gw_reservations' => 'reservations', 'gw_workflow' => 'workflow');

function kvgw_reply($id, $result) { fwrite(STDOUT, json_encode(array('jsonrpc' => '2.0', 'id' => $id, 'result' => $result), JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }
function kvgw_reply_err($id, $code, $msg) { fwrite(STDOUT, json_encode(array('jsonrpc' => '2.0', 'id' => $id, 'error' => array('code' => $code, 'message' => $msg)), JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }

while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === '') { continue; }
    $m = json_decode($line, true);
    if (!is_array($m)) { kvgw_reply_err(null, -32700, 'Parse error'); continue; }
    $id = isset($m['id']) ? $m['id'] : null;
    $method = isset($m['method']) ? (string)$m['method'] : '';
    if ($id === null) { continue; }
    switch ($method) {
        case 'initialize':
            kvgw_reply($id, array('protocolVersion' => isset($m['params']['protocolVersion']) ? (string)$m['params']['protocolVersion'] : '2025-06-18', 'capabilities' => array('tools' => new stdClass()),
                'serverInfo' => array('name' => 'kvgw', 'version' => '1.0.0'),
                'instructions' => 'Kurage Vibe Groupware（社内のグループウェア）を、合言葉に結びついた社員として読むだけの窓口です。朝に「今日の予定と、返事が要るメッセージと、承認待ちをまとめて」といった使い方をします。送信・掲示・予約・承認・ToDo の変更はできません。その社員が画面で見られないもの（他人どうしのメッセージなど）は返りません。呼び出しはサーバーに記録されます。'));
            break;
        case 'ping': kvgw_reply($id, array()); break;
        case 'tools/list': kvgw_reply($id, array('tools' => $TOOLS)); break;
        case 'tools/call':
            $name = isset($m['params']['name']) ? (string)$m['params']['name'] : '';
            $args = isset($m['params']['arguments']) ? (array)$m['params']['arguments'] : array();
            if (!isset($MAP[$name])) { kvgw_reply($id, array('content' => array(array('type' => 'text', 'text' => 'この道具は使えません: ' . $name)), 'isError' => true)); break; }
            list($ok, $text) = kvgw_bridge_api($MAP[$name], $args);
            kvgw_reply($id, array('content' => array(array('type' => 'text', 'text' => $text)), 'isError' => !$ok));
            break;
        default: kvgw_reply_err($id, -32601, 'Method not found: ' . $method);
    }
}
