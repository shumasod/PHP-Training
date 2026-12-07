<?php

declare(strict_types=1);

/**
 * リポジトリ健全性チェック。
 *
 * このリポジトリで実際に繰り返し発生した壊れ方だけを検査する。
 * 外部依存は無く、PHP さえあれば動く。
 *
 *   php tools/check-repo.php
 *
 * 検査項目:
 *   1. 構文エラー                    php -l
 *   2. <?php 開始タグの欠落          Web 経由でソースが平文で返る
 *   3. 拡張子の無い PHP ファイル      PHP として実行されず lint も素通り
 *   4. クラス名の重複                同時に読み込むと Fatal error
 *   5. 関数名の重複                  同時に読み込むと Fatal error
 *
 * 終了コード: 問題が 1 件でもあれば 1、無ければ 0。
 */

const REPO_ROOT = __DIR__ . '/../';

/** 走査から除外するディレクトリ */
const EXCLUDED_DIRS = ['.git', 'vendor', 'node_modules'];

/*
 * クラス名の重複について
 *
 * このリポジトリは learn_1 〜 learn_8 のように、章ごとに独立した
 * スナップショットを並べた構成になっている。learn_5/Kernel.php と
 * learn_8/Kernel.php が同じ App\Http\Kernel を宣言しているのは
 * 意図した重複であり、同時に読み込まれることはない。
 *
 * 一方で、同じディレクトリの中に同名クラスが 2 つあるのは事故で、
 * 実際に UserController が 3 箇所、StoreRequest が 2 箇所で
 * 宣言されている状態になっていた。
 *
 * そこで「トップレベルのディレクトリ」を独立した単位とみなし、
 * 同じ単位の中で重複したものだけを問題として報告する。
 * リポジトリ直下のファイルも 1 つの単位として扱う。
 */

/** @var list<string> */
$problems = [];

/**
 * @return list<string> リポジトリルートからの相対パス
 */
function listFiles(): array
{
    $root = realpath(REPO_ROOT);
    $iterator = new RecursiveIteratorIterator(
        new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            static function (SplFileInfo $file): bool {
                return !($file->isDir() && in_array($file->getFilename(), EXCLUDED_DIRS, true));
            }
        )
    );

    $files = [];
    foreach ($iterator as $file) {
        if ($file->isFile()) {
            $files[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }
    sort($files);

    return $files;
}

function isPhpFile(string $path): bool
{
    return str_ends_with($path, '.php') && !str_ends_with($path, '.blade.php');
}

/**
 * HTML / Blade テンプレートかどうか。
 * 最初の非空行が '<' か '@' で始まるものはテンプレートとみなす。
 * (JavaScript の function / class を PHP と誤検出しないため)
 */
function looksLikeTemplate(string $absolute): bool
{
    $handle = fopen($absolute, 'r');
    if ($handle === false) {
        return false;
    }

    try {
        while (($line = fgets($handle)) !== false) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            return $trimmed[0] === '<' || $trimmed[0] === '@';
        }
    } finally {
        fclose($handle);
    }

    return false;
}

// ---------------------------------------------------------------------------
// 1. 構文エラー
// ---------------------------------------------------------------------------
function checkSyntax(array $files, array &$problems): int
{
    $checked = 0;

    foreach ($files as $path) {
        if (!isPhpFile($path)) {
            continue;
        }
        $checked++;

        $absolute = REPO_ROOT . $path;
        exec(sprintf('php -l %s 2>&1', escapeshellarg($absolute)), $output, $status);
        if ($status !== 0) {
            $problems[] = sprintf('[syntax] %s: %s', $path, trim($output[0] ?? 'parse error'));
        }
        $output = [];
    }

    return $checked;
}

// ---------------------------------------------------------------------------
// 2. <?php 開始タグの欠落
// ---------------------------------------------------------------------------
function checkOpeningTags(array $files, array &$problems): int
{
    $checked = 0;

    foreach ($files as $path) {
        if (!isPhpFile($path)) {
            continue;
        }

        $absolute = REPO_ROOT . $path;
        $contents = (string) file_get_contents($absolute);

        if (str_contains($contents, '<?php') || str_contains($contents, '<?=')) {
            continue;
        }
        if (looksLikeTemplate($absolute)) {
            continue;
        }

        $checked++;

        // PHP のコードでしか出てこない書き出しがあるか
        if (preg_match('/^\s*(namespace|use|declare|abstract|final|class|interface|trait|enum|function|public|private|protected)\s/m', $contents)) {
            $problems[] = sprintf(
                '[open-tag] %s: <?php が無い。Web 経由でソースが平文で返る。',
                $path
            );
        }
    }

    return $checked;
}

// ---------------------------------------------------------------------------
// 3. 拡張子の無い PHP ファイル
// ---------------------------------------------------------------------------
function checkExtensions(array $files, array &$problems): void
{
    foreach ($files as $path) {
        $basename = basename($path);
        if (str_contains($basename, '.')) {
            continue;
        }
        // LICENSE などの慣習的な拡張子なしファイルは対象外
        if (in_array($basename, ['LICENSE', 'NOTICE', 'Dockerfile', 'Makefile', 'CODEOWNERS'], true)) {
            continue;
        }

        $contents = (string) file_get_contents(REPO_ROOT . $path);
        if (str_contains($contents, '<?php')) {
            $problems[] = sprintf(
                '[extension] %s: PHP コードだが拡張子が無い。PHP として実行されず、lint も素通りする。',
                $path
            );
        }
    }
}

// ---------------------------------------------------------------------------
// 4. クラス名の重複
// ---------------------------------------------------------------------------
/**
 * 1 つのトップレベルディレクトリの中に、さらに独立したスナップショットが
 * 入っている場所。ここに挙げたパスはそれぞれ別の単位として扱う。
 *
 * @var list<string>
 */
const SNAPSHOT_ROOTS = [
    'Laravel/lodge-app/step1',
    'Laravel/lodge-app/step2',
    'Laravel/lodge-app/step3',
    'Laravel/sql-corrector',
    'codeigniter-typeerror/before',
    'codeigniter-typeerror/after',
];

/**
 * ディレクトリではなく「1 ファイルが独立した単位」になっている場所。
 *
 * debug/ の 3 ファイルは同じ題材を段階的に書き換えたサンプルで、
 * debug_with_var_dump() などを同じ名前で宣言している。
 * 2 つ同時に読み込めば Fatal error になるが、
 *
 *     $ grep -rn "debug1-sample\|debug2\|debug3-10" --include=*.php . \
 *         | grep -E "require|include"
 *
 * のように require している箇所はリポジトリ内に無く、
 * それぞれ単独で読む前提のファイルである。
 * learn_5/Kernel.php と learn_8/Kernel.php が同じクラスを宣言して
 * いるのを許しているのと同じ扱いにする。
 *
 * ここに挙げるのは「意図した重複」に限ること。
 * 片方だけ直して食い違う事故を防ぐのがこの検査の目的なので、
 * 本来共通化すべきものを黙らせるために足してはいけない。
 *
 * @var list<string>
 */
const SNAPSHOT_FILES = [
    'debug/debug1-sample.php',
    'debug/debug2.php',
    'debug/debug3-10.php',
];

/**
 * パスが属する「単位」を返す。
 * SNAPSHOT_ROOTS に該当すればそれ、なければトップレベルのディレクトリ名、
 * リポジトリ直下のファイルなら '(root)'。
 */
function collisionGroup(string $path): string
{
    // 1 ファイルが独立した単位になっているもの
    if (in_array($path, SNAPSHOT_FILES, true)) {
        return $path;
    }

    foreach (SNAPSHOT_ROOTS as $root) {
        if (str_starts_with($path, $root . '/')) {
            return $root;
        }
    }

    $slash = strpos($path, '/');

    return $slash === false ? '(root)' : substr($path, 0, $slash);
}

function checkDuplicateClasses(array $files, array &$problems): int
{
    /** @var array<string, list<string>> $declarations 完全修飾名 => 宣言しているファイル */
    $declarations = [];

    foreach ($files as $path) {
        if (!isPhpFile($path)) {
            continue;
        }

        $contents = (string) file_get_contents(REPO_ROOT . $path);

        $namespace = '';
        if (preg_match('/^\s*namespace\s+([^;{\s]+)/m', $contents, $m) === 1) {
            $namespace = $m[1] . '\\';
        }

        if (preg_match_all('/^\s*(?:final\s+|abstract\s+)*(?:class|interface|trait|enum)\s+([A-Za-z_][A-Za-z0-9_]*)/m', $contents, $matches) === 0) {
            continue;
        }

        foreach ($matches[1] as $name) {
            $declarations[$namespace . $name][] = $path;
        }
    }

    $duplicates = 0;
    foreach ($declarations as $fqcn => $paths) {
        if (count($paths) < 2) {
            continue;
        }

        // 同じ単位の中で重複しているものだけを報告する
        $byGroup = [];
        foreach ($paths as $path) {
            $byGroup[collisionGroup($path)][] = $path;
        }

        foreach ($byGroup as $group => $groupPaths) {
            if (count($groupPaths) < 2) {
                continue;
            }

            $duplicates++;
            $problems[] = sprintf(
                '[duplicate-class] %s が %s 内の %d 箇所で宣言されている: %s',
                $fqcn,
                $group,
                count($groupPaths),
                implode(', ', $groupPaths)
            );
        }
    }

    return count($declarations);
}

// ---------------------------------------------------------------------------
// 5. 関数名の重複
// ---------------------------------------------------------------------------
/**
 * トップレベルで宣言された関数の重複を検査する。
 *
 * クラスと同じく、同名の関数を 2 つ読み込むと Fatal error になる。
 *
 *     PHP Fatal error:  Cannot redeclare h()
 *       (previously declared in learn_2/input.php:19)
 *       in learn_2/input2.php on line 35
 *
 * クラスだけ検査して関数を見ていなかったため、learn_2 の 3 ファイルが
 * h() を、2 ファイルが verifyCsrfToken() を重複宣言したまま通っていた。
 *
 * 実害は Fatal error だけではない。同じ関数が複数の場所にあると、
 * 片方だけが古い実装に戻っても気付けない。実際にこのリポジトリでは
 * マージ事故で input.php / input2.php の一方から verifyCsrfToken() が
 * 消え、CSRF 検証を素通りできる比較に戻っていたことがある。
 *
 * クラス側と同じ collisionGroup() を使い、同じ単位の中で重複した
 * ものだけを報告する。
 */
function checkDuplicateFunctions(array $files, array &$problems): int
{
    /** @var array<string, list<string>> $declarations 完全修飾名 => 宣言しているファイル */
    $declarations = [];

    foreach ($files as $path) {
        if (!isPhpFile($path)) {
            continue;
        }

        $contents = (string) file_get_contents(REPO_ROOT . $path);

        $namespace = '';
        if (preg_match('/^\s*namespace\s+([^;{\s]+)/m', $contents, $m) === 1) {
            $namespace = $m[1] . '\\';
        }

        // トークナイザでコメントと文字列を落としてから探す。
        // 正規表現だけだと「修正前はこう書いていた」と関数定義を
        // 引用したコメントまで宣言として数えてしまう。
        $names = topLevelFunctionNames($contents);

        foreach ($names as $name) {
            $declarations[$namespace . $name][] = $path;
        }
    }

    $duplicates = 0;
    foreach ($declarations as $fqname => $paths) {
        if (count($paths) < 2) {
            continue;
        }

        $byGroup = [];
        foreach ($paths as $path) {
            $byGroup[collisionGroup($path)][] = $path;
        }

        foreach ($byGroup as $group => $groupPaths) {
            if (count($groupPaths) < 2) {
                continue;
            }

            $duplicates++;
            $problems[] = sprintf(
                '[duplicate-function] %s() が %s 内の %d 箇所で宣言されている: %s',
                $fqname,
                $group,
                count($groupPaths),
                implode(', ', $groupPaths)
            );
        }
    }

    return count($declarations);
}

/**
 * ファイルスコープ (クラスの外) で宣言された関数名を返す。
 *
 * メソッドを拾わないよう、波括弧の深さが 0 のところにある
 * function だけを数える。無名関数は名前が続かないので自然に外れる。
 *
 * @return list<string>
 */
function topLevelFunctionNames(string $contents): array
{
    $tokens = @token_get_all($contents);
    $names = [];
    $depth = 0;
    $count = count($tokens);

    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];

        if (!is_array($token)) {
            if ($token === '{') {
                $depth++;
            } elseif ($token === '}') {
                $depth--;
            }
            continue;
        }

        // 波括弧を開かない構文 (${...} など) は上の分岐で数えている。
        if ($token[0] === T_CURLY_OPEN || $token[0] === T_DOLLAR_OPEN_CURLY_BRACES) {
            $depth++;
            continue;
        }

        if ($token[0] !== T_FUNCTION || $depth !== 0) {
            continue;
        }

        // function の次の意味のあるトークンが名前
        for ($j = $i + 1; $j < $count; $j++) {
            $next = $tokens[$j];
            if (is_array($next) && in_array($next[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            if (is_array($next) && $next[0] === T_STRING) {
                $names[] = $next[1];
            }
            // 無名関数 ('(' や & が来る) はここで終了
            break;
        }
    }

    return $names;
}

// ---------------------------------------------------------------------------

$files = listFiles();

$syntaxChecked = checkSyntax($files, $problems);
$tagChecked    = checkOpeningTags($files, $problems);
checkExtensions($files, $problems);
$classCount    = checkDuplicateClasses($files, $problems);
$functionCount = checkDuplicateFunctions($files, $problems);

printf("走査したファイル: %d\n", count($files));
printf("  構文チェック:       %d ファイル\n", $syntaxChecked);
printf("  開始タグ検査:       %d ファイル (テンプレートは除外)\n", $tagChecked);
printf("  クラス宣言:         %d 件\n", $classCount);
printf("  関数宣言:           %d 件 (ファイルスコープのみ)\n", $functionCount);
echo "\n";

if ($problems === []) {
    echo "問題は見つかりませんでした。\n";
    exit(0);
}

printf("%d 件の問題:\n\n", count($problems));
foreach ($problems as $problem) {
    echo '  ' . $problem . "\n";
}

exit(1);
