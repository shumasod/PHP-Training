<?php
// セキュアなセッション設定
ini_set('session.cookie_httponly', 1);
ini_set('session.cookie_secure', 1);
ini_set('session.use_strict_mode', 1);
ini_set('session.cookie_samesite', 'Strict');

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
    // ENT_SUBSTITUTE を足す理由は learn/form_security.php の h() と同じ。
    // フラグを明示すると既定値から ENT_SUBSTITUTE が外れ、
    // 不正な UTF-8 を含む値が空文字になって消える。
    echo htmlspecialchars((string) $_SESSION['visited'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '回目の訪問です<br>';

    if (isset($_SESSION['date'])) {
        echo '前回訪問は' . htmlspecialchars((string) $_SESSION['date'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . 'です';
        $_SESSION['date'] = date('c');
    }

    // setcookie("id", 'aaa')
    //
    // 修正前はここで $_SESSION と $_COOKIE を var_dump していた。
    //
    //     echo '<pre>';
    //     var_dump($_SESSION);
    //     echo '</pre>';
    //
    //     echo '<pre>';
    //     var_dump($_COOKIE);
    //     echo '</pre>';
    //
    // 2 つの問題があった。
    //
    // 1. var_dump は HTML エスケープをしない
    //
    //    $_COOKIE の中身は利用者 (攻撃者) が自由に決められる。
    //    クッキーを 1 つ仕込むだけでスクリプトが動く。
    //
    //      $ curl -b 'tracking=<script>alert(1)</script>' \
    //          http://127.0.0.1:8791/learn/sessiontest_1.php
    //        ["tracking"]=>
    //        string(25) "<script>alert(1)</script>"
    //
    //    そのまま出ている。同じ問題は learn_2/input2.php の
    //    var_dump($_POST) で既に直してあり、こちらが残っていた。
    //
    // 2. セッションの中身を画面に出している
    //
    //    エスケープしたとしても、セッションに入っている値を
    //    そのまま表示するのは情報漏洩。ログイン情報や権限を
    //    持たせるようになった時点でそれが露出する。
    //
    // 送信内容やセッションの確認はブラウザの開発者ツールで足りるため、
    // 出力ごと削除する。
    //
    // なお、元のコードは echo `<pre>`; とバッククォートで書かれていた。
    // PHP のバッククォートは文字列ではなく shell_exec() と等価な
    // 実行演算子で、シェルに `<pre>` を渡していた
    //（出力リダイレクトとして解釈される）。

}
?>
</body>
</html>
