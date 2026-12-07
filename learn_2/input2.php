<?php
session_start();

require_once __DIR__ . '/../learn/validation.php';


// var_dump(EnumAge::teenth->value);
// var_dump(EnumAge::teenth->label());

// var_dump(EnumAge::teenth->label2());
// var_dump(EnumAge::cases());
// foreach (EnumAge::cases() as $ages) {
//     var_dump($ages->label());
// }

header('X-FRAME-OPTIONS:DENY');

// スーパーグローバル変数　php 9種類
// 連想配列

// 修正前はここで毎回 var_dump($_POST) を出していた。
//
// var_dump は HTML エスケープをしないため、
//
//     name=<script>alert(document.cookie)</script>
//
// を送るだけでスクリプトが動く（反射型 XSS）。
// 送信内容の確認はブラウザの開発者ツールで足りるので削除する。

function h(?string $str): string
{
    // PHP 8.1 以降、htmlspecialchars() に null を渡すと Deprecated になる。
    // ENT_SUBSTITUTE を足して、不正な UTF-8 バイト列は空文字ではなく
    // 置換文字へ落とす（空文字になるとエスケープが素通りしたように見えるため）。
    return htmlspecialchars($str ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * CSRF トークンを検証する。
 *
 * 修正前は次のように書かれていた。
 *
 *     if (verifyCsrfToken())
 *
 * この比較には 2 つの問題がある。
 *
 * 1. トークン検証を素通りできる
 *    どちらのキーも未定義だと、PHP 8 では Warning が出たうえで
 *    両辺とも null になり、null === null が true になる。
 *    つまりセッションにトークンが無い状態で、csrf を一切含まない
 *    POST を送ると検証を通過してしまう。
 *
 * 2. タイミング攻撃に対して安全でない
 *    === は最初に異なるバイトが見つかった時点で false を返すため、
 *    比較にかかる時間からトークンを 1 バイトずつ推測できる。
 *    hash_equals() は長さに比例した一定時間で比較する。
 */
function verifyCsrfToken(): bool
{
    $sessionToken = $_SESSION['csrfToken'] ?? '';
    $postedToken  = $_POST['csrf'] ?? '';

    // 空同士が一致してしまわないよう、実在することを先に確認する。
    if (!is_string($sessionToken) || $sessionToken === ''
        || !is_string($postedToken) || $postedToken === '') {
        return false;
    }

    return hash_equals($sessionToken, $postedToken);
}

// 入力、確認、完了　input.php, confirm.php, thanks.php
// CSRF 偽物のinput.php→悪意のあるページ
// input.php

$pageFlag = 0;
$errors = validation($_POST);


if (!empty($_POST['btn_confirm']) && empty($errors)) {
    $pageFlag = 1;
}
if (!empty($_POST['btn_submit'])) {
    $pageFlag = 2;
}
?>

<?php
    // 年齢の選択肢。
    //
    // キーがそのまま <option value> になり、POST されて
    // learn/validation.php の検証にかかる。
    //
    // 修正前はキーが '1'〜'6' だった。一方 validation() が許可するのは
    //
    //     $allowedAges = ['10', '20', '30', '40', '50', '60'];
    //
    // の 6 値だけなので、このフォームから送れる値はすべて範囲外となり、
    // 何を選んでも「「年齢」は必須です。」で確認画面に進めなかった。
    //
    // 同じ章の learn_2/input.php は 10〜60 を直接書いており、
    // 2 つのファイルで符号化が食い違っていた。
    // 検証側に合わせて 10〜60 に統一する。
    $age_txt = [
        '10' => '~19歳',
        '20' => '20歳~29歳',
        '30' => '30歳~39歳',
        '40' => '40歳~49歳',
        '50' => '50歳~59歳',
        '60' => '60歳~',
    ];
?>

<!doctype html>
<html lang="ja">

<head>
    <!-- Required meta tags -->
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">

    <!-- Bootstrap CSS -->
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.0/css/bootstrap.min.css"
        integrity="sha384-9aIt2nRpC12Uk9gS9baDl411NQApFmC26EwAOH8WgZl5MYYxFfc+NcPb1dKGj7Sk" crossorigin="anonymous">

    <title>Hello, world!</title>
</head>

<body>
    <?php
    // CSRF 検証に失敗したときに何も表示されない問題への対応。
    //
    // 修正前は if (verifyCsrfToken()) が偽のとき、その分岐の中身が
    // まるごと出力されないだけだった。利用者からは真っ白なページに見え、
    // 原因が分からないまま再送信を繰り返すことになる。
    // （セッション切れでトークンが消えた場合に普通に起きる）
    $csrfFailed = ($pageFlag === 1 || $pageFlag === 2) && !verifyCsrfToken();
    ?>
    <?php if ($csrfFailed) : ?>
        <div class="container mt-5">
            <div class="alert alert-danger" role="alert">
                セッションの有効期限が切れたか、リクエストが正しくありません。
                <a href="<?php echo h(basename(__FILE__)); ?>">最初からやり直してください。</a>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($pageFlag === 1): ?>
    <?php if (verifyCsrfToken()): ?>
    <?php
    // セッション固定攻撃対策としてセッションIDを再生成する。
    //
    // 修正前は input2.php に session_regenerate_id() が 1 つも
    // 無かった。learn_2/input.php は同じ 2 箇所 (確認画面と完了画面)
    // で呼んでいるので、同じ流れの 2 ファイルで対策が片方だけに
    // 入っている状態だった。
    //
    //     $ grep -c 'session_regenerate_id' learn_2/input.php learn_2/input2.php
    //     learn_2/input.php:2
    //     learn_2/input2.php:0
    //
    // 攻撃者が先に発行させたセッション ID を被害者に使わせると
    // (URL に埋める、サブドメインからクッキーを書く、など)、
    // 被害者がフォームを進めても ID が変わらないため、
    // 攻撃者は同じ ID で同じセッションを共有できる。
    // 入力途中の氏名・メールアドレス・問い合わせ内容が
    // セッションに載る作りなら、それを覗けることになる。
    //
    // 引数の true は古いセッションファイルを削除する指定。
    // 省略すると古い ID でもセッションが残り続ける。
    session_regenerate_id(true);
    ?>
    <form method="POST" action="input2.php">
        <div class="container">
            <div class="row">
                <div class="col-mb-6">
                    <div class="form-group">
                        <label for="your_name">氏名</label>
                        <?php echo h($_POST['your_name'] ?? ''); ?>
                    </div>

                    <div class="form-group">
                        <label for="email">メールアドレス</label>
                        <?php echo h($_POST['email'] ?? ''); ?>
                    </div>

                    <div class="form-group">
                        <label for="url">ホームページ</label>
                        <?php
                            // 確認画面なので、他の項目と同じく読み取り専用の
                            // テキストとして表示する。
                            //
                            // 修正前はここだけ編集可能な <input> だった。
                            // しかも name 属性が無いので、利用者がこの欄を
                            // 書き換えても送信されず、すぐ下の
                            // <input type="hidden" name="url"> が持つ
                            // 元の値がそのまま送られていた。
                            // 「直せるように見えて直らない」入力欄だった。
                        ?>
                        <?php echo h($_POST['url'] ?? ''); ?>
                    </div>

                    <div class="form-group">
                        <label>性別</label>
                        <?php
                        if (($_POST['gender'] ?? '') === '0') {
                            echo '男性';
                        }
                        if (($_POST['gender'] ?? '') === '1') {
                            echo '女性';
                        }
                        ?>
                    </div>

                    <div class="form-group">
                        <label for="age">年齢</label>
                        <?= $age_txt[$_POST['age'] ?? ''] ?? '' ?>


                    </div>

                    <div class="form-group">
                        <label for="contact">お問い合わせ内容</label>
                        <?php echo h($_POST['contact'] ?? ''); ?>
                    </div>

                    <input type="submit" name="back" value="戻る">
                    <input type="submit" name="btn_submit" value="送信する">
                    <input type="hidden" name="your_name" value="<?php echo h($_POST['your_name'] ?? ''); ?>">
                    <input type="hidden" name="email" value="<?php echo h($_POST['email'] ?? ''); ?>">
                    <input type="hidden" name="url" value="<?php echo h($_POST['url'] ?? ''); ?>">
                    <input type="hidden" name="gender" value="<?php echo h($_POST['gender'] ?? ''); ?>">
                    <input type="hidden" name="contact" value="<?php echo h($_POST['contact'] ?? ''); ?>">
                    <input type="hidden" name="csrf" value="<?php echo h($_POST['csrf'] ?? ''); ?>">
                </div>
            </div>
        </div>
   
        </form>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($pageFlag === 2): ?>
        <?php if (verifyCsrfToken()): ?>
            <?php
            // 確認画面と同じ理由でここでも再生成する。
            // 理由は pageFlag === 1 側のコメントを参照。
            session_regenerate_id(true);
            ?>
            送信が完了しました。
            <?php unset($_SESSION['csrfToken']); ?>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($pageFlag === 0): ?>
        <?php
        if (!isset($_SESSION['csrfToken'])) {
            $csrfToken = bin2hex(random_bytes(32));
            $_SESSION['csrfToken'] = $csrfToken;
        }
        $token = $_SESSION['csrfToken'];
        ?>

        <?php if (!empty($errors) && !empty($_POST['btn_confirm'])) : ?>
            <ul>
                <?php foreach ($errors as $error) : ?>
                    <li><?php echo h($error); ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <div class="container">
            <div class="row">
                <div class="col-mb-6">
                    <form method="POST" action="input2.php">
                        <div class="form-group">
                            <label for="your_name">氏名</label>
                            <input type="text" class="form-control" id="your_name" name="your_name"
                                value="<?php echo !empty($_POST['your_name']) ? h($_POST['your_name'] ?? '') : ''; ?>" required>
                        </div>

                        <div class="form-group">
                            <label for="email">メールアドレス</label>
                            <input type="email" class="form-control" id="email" name="email"
                                value="<?php echo !empty($_POST['email']) ? h($_POST['email'] ?? '') : ''; ?>" required>
                        </div>

                        <div class="form-group">
                            <label for="url">ホームページ</label>
                            <?php
                                // name 属性が無かった。
                                // ブラウザは name を持つコントロールしか送信しないため、
                                // 利用者が入力した URL は一切サーバに届かず、
                                // $_POST['url'] は常に未設定だった。
                            ?>
                            <input type="url" class="form-control" id="url" name="url"
                                value="<?php echo h($_POST['url'] ?? ''); ?>">
                        </div>

                        <div class="form-group">
                            <label>性別</label>
                            <div class="form-check">
                                <input type="radio" class="form-check-input" name="gender" id="gender1" value="0"
                                    <?php echo (!empty($_POST['gender']) && ($_POST['gender'] ?? '') === '0') ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="gender1">男性</label>
                            </div>
                            <div class="form-check">
                                <input type="radio" class="form-check-input" name="gender" id="gender2" value="1"
                                    <?php echo (!empty($_POST['gender']) && ($_POST['gender'] ?? '') === '1') ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="gender2">女性</label>
                            </div>
                        </div>

                        <div class="form-group">
    <label for="age">年齢</label>
    <select class="form-control" id="age" name="age">
        <option value="">選択してください。</option>
        <?php foreach ($age_txt as $key => $value) : ?>
            <?php
                // $key を (string) で包んでいる理由。
                //
                // PHP の配列は「数値として解釈できる文字列キー」を
                // 自動的に int へ変換する。$age_txt のキーは
                // ソース上は '10' のような文字列リテラルだが、
                // 取り出した時点では int になっている。
                //
                //     $a = ['10' => '~19歳'];
                //     foreach ($a as $k => $v) { var_dump($k); }
                //     int(10)
                //
                // $_POST の値は常に文字列なので、修正前の
                //     ($_POST['age'] ?? '') === $key
                // は string === int の比較になり、常に false だった。
                // その結果、入力し直しや検証エラーで戻ってきたときに
                // 選んだ年齢が毎回リセットされていた。
                //
                // 曖昧な == に緩めるのではなく、両辺を文字列に揃えて
                // === のままにしておく。
                $selectedAge = (string) ($_POST['age'] ?? '');
            ?>
            <option value="<?= h((string) $key) ?>" <?php echo ($selectedAge !== '' && $selectedAge === (string) $key) ? 'selected' : ''; ?>><?= h($value) ?></option>
        <?php endforeach ?>

        <!-- <option value="10" <?php echo (!empty($_POST['age']) && ($_POST['age'] ?? '') === '10') ? 'selected' : ''; ?>>10代</option>
        <option value="20" <?php echo (!empty($_POST['age']) && ($_POST['age'] ?? '') === '20') ? 'selected' : ''; ?>>20代</option>
        <option value="30" <?php echo (!empty($_POST['age']) && ($_POST['age'] ?? '') === '30') ? 'selected' : ''; ?>>30代</option>
        <option value="40" <?php echo (!empty($_POST['age']) && ($_POST['age'] ?? '') === '40') ? 'selected' : ''; ?>>40代</option>
        <option value="50" <?php echo (!empty($_POST['age']) && ($_POST['age'] ?? '') === '50') ? 'selected' : ''; ?>>50代</option>
        <option value="60" <?php echo (!empty($_POST['age']) && ($_POST['age'] ?? '') === '60') ? 'selected' : ''; ?>>60代</option> -->
    </select>
</div>


                        <div class="form-group">
                            <label for="contact">お問い合わせ内容</label>
                            <textarea class="form-control" id="contact" rows="3" name="contact"><?php echo !empty($_POST['contact']) ? h($_POST['contact'] ?? '') : ''; ?></textarea>
                        </div>

                        <div class="form-check">
                            <input type="checkbox" class="form-check-input" id="caution" name="caution" required>
                            <label class="form-check-label" for="caution">注意事項にチェックする</label>
                        </div>

                        <input class="btn btn-info" type="submit" name="btn_confirm" value="確認する">
                        <input type="hidden" name="csrf" value="<?php echo $token; ?>">
                    </form>
                </div><!-- .col-mb-6 -->
            </div>
        </div>
    <?php endif; ?>

    <!-- Optional JavaScript -->
    <!-- jQuery first, then Popper.js, then Bootstrap JS -->
    <script src="https://code.jquery.com/jquery-3.5.1.slim.min.js"
        integrity="sha384-DfXdz2htPH0lsSSs5nCTpuj/zy4C+OGpamoFVy38MVBnE+IbbVYUew+OrCXaRkfj"
        crossorigin="anonymous"></script>
    <script src="https://cdn.jsdelivr.net/npm/popper.js@1.16.0/dist/umd/popper.min.js"
        integrity="sha384-Q6E9RHvbIyZFJoft+2mJbHaEWldlvI9IOYy5n3zV9zzTtmI3UksdQRVvoxMfooAo"
        crossorigin="anonymous"></script>
    <script src="https://stackpath.bootstrapcdn.com/bootstrap/4.5.0/js/bootstrap.min.js"
        integrity="sha384-OgVRvuATP1z7JjHLkuOU7Xw704+h835Lr+6QL9UvYjZE3Ipu6Tp75j7Bh/kR0JKI"
        crossorigin="anonymous"></script>
</body>

</html>
?>
