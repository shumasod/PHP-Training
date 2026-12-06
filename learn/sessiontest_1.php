<?php
// セキュアなセッション設定
ini_set('session.cookie_httponly', 1);

// cookie_secure は接続が HTTPS かどうかで切り替える。
//
// 修正前は 1 を直接書いていた。Secure 属性の付いたクッキーは
// ブラウザが平文 HTTP では保存・送信しない。
//
//   $ curl -D - http://127.0.0.1:8792/learn/sessiontest_1.php | grep -i set-cookie
//   Set-Cookie: PHPSESSID=...; path=/; secure; HttpOnly; SameSite=Strict
//
// http:// のレスポンスに secure が付いている。
// http://localhost と http://127.0.0.1 は主要なブラウザが
// 安全なコンテキストとして扱うのでそのまま動くが、
// localhost 以外の平文 HTTP で開くとクッキーが保存されず、
// セッションが黙って毎回作り直される。
// エラーは出ないので原因を追いにくい。
//
// 同じリポジトリの SessionManager.php は
//
//     ini_set('session.cookie_secure', $this->isHttps() ? '1' : '0');
//
// と条件付きで設定しており、こちらだけ固定値だった。
// 判定ロジックも SessionManager::isHttps() に合わせている。
ini_set('session.cookie_secure', isHttpsRequest() ? '1' : '0');

ini_set('session.use_strict_mode', 1);
ini_set('session.cookie_samesite', 'Strict');

// セッション ID を URL に載せない。
// 有効だと Referer やアクセスログ経由で ID が漏れる。
//
// PHP の既定値は use_only_cookies='1' / use_trans_sid='0' なので
// 現状でも URL には出ない。php.ini で変更された環境でも
// このページだけは安全側に倒れるよう明示しておく。
ini_set('session.use_only_cookies', '1');
ini_set('session.use_trans_sid', '0');

/**
 * 接続が HTTPS かどうか。
 *
 * SessionManager::isHttps() と同じ判定。
 * あちらは private メソッドなのでここから呼べず、同じ内容を置いている。
 */
function isHttpsRequest(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off') {
        return true;
    }

    // CLI では SERVER_PORT が存在しないため ?? で受ける。
    if (($_SERVER['SERVER_PORT'] ?? null) == 443) {
        return true;
    }

    // X-Forwarded-Proto はクライアントが自由に送れるヘッダなので、
    // 信頼できるリバースプロキシ配下でのみ参照すること。
    // プロキシがこのヘッダを必ず上書きする設定になっているかを確認する。
    return isset($_SERVER['HTTP_X_FORWARDED_PROTO'])
        && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https';
}

session_start();
?>

<html>
<head></head>
<body>

<?php
if (!isset($_SESSION['visited'])) {
    echo '初回訪問です';
    $_SESSION['visited'] = 1;
    $_SESSION['date'] = date('c');
} else {
    $visited = $_SESSION['visited'];
    $visited++;
    $_SESSION['visited'] = $visited;

    // XSS対策: セッション値をエスケープして出力
    echo htmlspecialchars($_SESSION['visited'], ENT_QUOTES, 'UTF-8') . '回目の訪問です<br>';

    if (isset($_SESSION['date'])) {
        echo '前回訪問は' . htmlspecialchars($_SESSION['date'], ENT_QUOTES, 'UTF-8') . 'です';
        $_SESSION['date'] = date('c');
    }

    // setcookie("id", 'aaa')
    //
    // 注意: ここは元々 echo `<pre>`; と書かれていた。
    // PHP のバッククォートは文字列ではなく shell_exec() と等価な実行演算子で、
    // シェルに `<pre>` を渡していた（出力リダイレクトとして解釈される）。
    // 文字列として出したいのでシングルクォートに直す。
    echo '<pre>';
    var_dump($_SESSION);
    echo '</pre>';

    echo '<pre>';
    var_dump($_COOKIE);
    echo '</pre>';

}
?>
</body>
</html>
