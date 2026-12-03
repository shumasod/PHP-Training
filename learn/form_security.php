<?php

declare(strict_types=1);

/**
 * フォーム周りの共通処理。
 *
 * 切り出した理由。
 *
 * h() と verifyCsrfToken() は learn_2 の中で同じ内容が複数回
 * 宣言されていた。
 *
 *     h()                learn_2/input.php, learn_2/input2.php,
 *                        learn_2/rss.php (と learn_1/test1.php)
 *     verifyCsrfToken()  learn_2/input.php, learn_2/input2.php
 *
 * input.php と input2.php の 2 つは本文が 1 バイト単位で同一だった
 * (関数本体の SHA-256 が一致)。
 *
 * これで実際に起きた事故がある。
 * 以前のマージで input.php と input2.php の一方から
 * verifyCsrfToken() が丸ごと消え、素の
 *
 *     $_POST['csrf'] === $_SESSION['csrfToken']
 *
 * に戻っていた。この比較はどちらのキーも未定義だと
 * null === null で真になるため、検証を素通りできる。
 * 同じコードが 2 箇所にあると、片方だけ古い実装に戻っても
 * もう片方が正しいままなので気付きにくい。
 *
 * また同じディレクトリに同名の関数が 2 つあると、両方を
 * 読み込んだ時点で Fatal error になる。
 *
 *     $ php -r 'require "learn_2/input.php"; require "learn_2/input2.php";'
 *     PHP Fatal error:  Cannot redeclare h()
 *
 * 現状はどちらも単独のページなので同時に読み込まれる経路は無いが、
 * 共通部分を切り出せば重複そのものが無くなる。
 *
 * learn_1/test1.php はこのファイルを使っていない。
 * あちらは章ごとに独立したスナップショットという扱いで、
 * learn_2 から参照されることもないため手を入れていない。
 */

/**
 * HTML として出力してよい形に変換する。
 *
 * PHP 8.1 以降、htmlspecialchars() に null を渡すと Deprecated になる。
 * ENT_SUBSTITUTE を足して、不正な UTF-8 バイト列は空文字ではなく
 * 置換文字へ落とす（空文字になるとエスケープが素通りしたように見えるため）。
 */
function h(?string $str): string
{
    return htmlspecialchars($str ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * CSRF トークンを検証する。
 *
 * 修正前は次のように書かれていた。
 *
 *     $_POST['csrf'] === $_SESSION['csrfToken']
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
