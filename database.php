<?php

// -----------------------------------------------------------------------------
// 設定セクション / Configuration Section
// -----------------------------------------------------------------------------
// ここでデータベース接続情報やテーブルのスキーマを自由にカスタマイズします。
// Customize your database connection and table schema here.
// -----------------------------------------------------------------------------

// セキュリティ向上のため、環境変数から認証情報を読み込む
//
// 修正前の既定値には 2 つの問題があった。
//
//     'username' => getenv('DB_USER') ?: 'your_username',
//     'password' => getenv('DB_PASSWORD') ?: '',
//     'dbname'   => getenv('DB_NAME') ?: 'your_database',
//
// 1. DB_PASSWORD が未設定だと空パスワードで接続を試みる
//
//    空パスワードは「パスワードを使わない」という指定として
//    そのまま mysqli へ渡る。root にパスワードが設定されていない
//    MySQL が相手だと、設定漏れのまま接続が成功する。
//    意図せず特権ユーザーで繋がっていることに気付けない。
//    しかもこのファイルは接続後に CREATE TABLE まで実行する。
//
// 2. 'your_username' / 'your_database' というプレースホルダ
//
//    設定漏れを接続エラーとして遅れて知ることになり、
//    原因も分かりにくい。
//
// 必要な環境変数が無ければ接続を試みずに止める。
// db.php と secure_query.php に入れたのと同じ方針。
$requiredEnv = ['DB_HOST', 'DB_USER', 'DB_PASSWORD', 'DB_NAME'];
$databaseConfig = [];
$missingEnv = [];
foreach ($requiredEnv as $envKey) {
    $envValue = getenv($envKey);
    if ($envValue === false || $envValue === '') {
        $missingEnv[] = $envKey;
        continue;
    }
    $databaseConfig[$envKey] = $envValue;
}

if ($missingEnv !== []) {
    // 足りない「変数名」だけを出す。値は出さない。
    error_log('DB 接続情報が設定されていません: ' . implode(', ', $missingEnv));
    http_response_code(500);
    echo 'データベースの設定が未完了です。', PHP_EOL;

    // exit('文字列') は終了コード 0 になる。
    // 設定不備で正常終了を返すと、呼び出し元が成功と見なして進む。
    exit(1);
}

$databaseConfig = [
    'host'     => $databaseConfig['DB_HOST'],
    'username' => $databaseConfig['DB_USER'],
    'password' => $databaseConfig['DB_PASSWORD'],
    'dbname'   => $databaseConfig['DB_NAME'],
];

$tableSchema = [
    // テーブルの物理名（データベース内で使用される名前）
    'tableName' => 'business_directory',

    // カラムの定義
    // 'db_column_name' => [
    //     'display' => '表示名',
    //     'type' => 'データ型(制約)',
    // ]
    'columns' => [
        'id' => [
            'display' => 'ID',
            'type' => 'INT AUTO_INCREMENT PRIMARY KEY',
        ],
        'store_name' => [
            'display' => '店舗・会社名',
            'type' => 'VARCHAR(255) NOT NULL',
        ],
        'category' => [
            'display' => 'カテゴリ',
            'type' => 'VARCHAR(100)',
        ],
        'address' => [
            'display' => '住所',
            'type' => 'VARCHAR(255)',
        ],
        'phone_number' => [
            'display' => '電話番号',
            'type' => 'VARCHAR(20)',
        ],
        'description' => [
            'display' => '説明・PR',
            'type' => 'TEXT',
        ],
        'website' => [
            'display' => 'ウェブサイト',
            'type' => 'VARCHAR(255)',
        ],
        'posted_date' => [
            'display' => '掲載日',
            'type' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP',
        ]
    ]
];

// -----------------------------------------------------------------------------
// PHPロジックセクション / PHP Logic Section
// -----------------------------------------------------------------------------
// 通常、このセクションを編集する必要はありません。
// You usually don't need to edit this section.
// -----------------------------------------------------------------------------

/**
 * テーブル名・カラム名として安全に使える文字列かを検証し、バッククォートで囲みます。
 * Validates an identifier and wraps it in backticks.
 *
 * mysqli::real_escape_string() は識別子のエスケープには使えない。
 * エスケープするのは ' " \ NUL などであって、識別子の区切り文字である
 * バッククォートは対象外なので、
 *
 *     `t` (SELECT ...) -- `
 *
 * のような値を渡されるとクォートの外へ抜け出せてしまう。
 * 識別子はバインドできないため、使ってよい文字を限定するしかない。
 *
 * @param string $identifier 検証対象のテーブル名またはカラム名
 * @return string バッククォートで囲んだ識別子
 * @throws InvalidArgumentException 使用できない文字が含まれる場合
 */
function quoteIdentifier(string $identifier): string
{
    if (!preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/', $identifier)) {
        throw new InvalidArgumentException("Invalid SQL identifier: {$identifier}");
    }

    return '`' . $identifier . '`';
}

/**
 * カラムの型定義として安全な文字列かを検証します。
 * Validates a column type definition.
 *
 * 型定義は CREATE TABLE へそのまま埋め込まれるため、
 * ここを通る文字列は DDL の一部になる。想定される字句だけを許可する。
 *
 * @param string $type 検証対象の型定義 (e.g. 'VARCHAR(255) NOT NULL')
 * @return string 検証済みの型定義
 * @throws InvalidArgumentException 使用できない文字が含まれる場合
 */
function validateColumnType(string $type): string
{
    if (!preg_match('/\A[A-Za-z0-9_(),\' ]+\z/', $type)) {
        throw new InvalidArgumentException("Invalid column type: {$type}");
    }

    return $type;
}

/**
 * データベースに接続し、接続オブジェクトを返します。
 * Connects to the database and returns the connection object.
 * @param array $config データベース設定
 * @return mysqli|null 接続オブジェクトまたはエラー時にnull
 */
function connectDatabase(array $config): ?mysqli
{
    try {
        // mysqliのレポートモードを設定して、エラーを例外としてスローするようにする
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $conn = new mysqli($config['host'], $config['username'], $config['password'], $config['dbname']);
        $conn->set_charset('utf8mb4');
        return $conn;
    } catch (Exception $e) {
        // 例外メッセージを画面に出さない。
        //
        // mysqli の接続例外には、ホスト名・ユーザー名・
        // 「そのユーザーは存在しない / パスワードが違う」といった
        // 認証の失敗理由まで含まれる。
        // 詳細はログへ送り、画面には汎用メッセージだけを出す。
        error_log('DB connection failed: ' . $e->getMessage());
        $GLOBALS['errorMessage'] = 'データベースに接続できませんでした。設定を確認してください。';
        return null;
    }
}

/**
 * スキーマ定義に基づいてテーブルを作成します。
 * Creates the table based on the schema definition if it doesn't exist.
 * @param mysqli $conn データベース接続オブジェクト
 * @param array $schema テーブルスキーマ定義
 * @return bool 成功した場合はtrue
 */
function createTableIfNotExists(mysqli $conn, array $schema): bool
{
    try {
        $tableName = quoteIdentifier($schema['tableName']);
        $columnsSql = [];
        foreach ($schema['columns'] as $colName => $colDetails) {
            $columnsSql[] = quoteIdentifier($colName) . ' ' . validateColumnType($colDetails['type']);
        }
        $columnsSqlString = implode(', ', $columnsSql);

        $sql = "CREATE TABLE IF NOT EXISTS {$tableName} ({$columnsSqlString}) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
        $conn->query($sql);

        // テーブルが空の場合、サンプルデータを挿入
        $result = $conn->query("SELECT COUNT(*) as count FROM {$tableName}");
        $row = $result->fetch_assoc();
        if ($row['count'] == 0) {
            insertSampleData($conn, $schema);
        }
        return true;
    } catch (Exception $e) {
        // SQL の例外メッセージにはクエリ本文やテーブル定義が含まれるため、
        // ログにのみ残す。
        error_log('Table operation failed: ' . $e->getMessage());
        $GLOBALS['errorMessage'] = 'テーブルの準備に失敗しました。';
        return false;
    }
}

/**
 * スキーマ定義に基づいてサンプルデータを挿入します。
 * Inserts sample data based on the schema definition.
 * @param mysqli $conn データベース接続オブジェクト
 * @param array $schema テーブルスキーマ定義
 */
function insertSampleData(mysqli $conn, array $schema) {
    $tableName = quoteIdentifier($schema['tableName']);

    // 挿入するカラムのリストを作成 (AUTO_INCREMENTは除く)
    $columnNames = array_keys($schema['columns']);
    $insertColumns = array_filter($columnNames, function($colName) use ($schema) {
        return strpos($schema['columns'][$colName]['type'], 'AUTO_INCREMENT') === false;
    });
    $columnsSqlString = implode(', ', array_map('quoteIdentifier', $insertColumns));

    // サンプルデータ
    $samples = [
        [
            'store_name' => '特製ラーメン 麺屋とも',
            'category' => '飲食店',
            'address' => '大阪府大阪市北区梅田1-1-1',
            'phone_number' => '06-1234-5678',
            'description' => '濃厚豚骨スープが自慢のラーメン店です。ホール・キッチンスタッフ募集中！',
            'website' => 'https://example.com/menyado',
            'posted_date' => date('Y-m-d H:i:s')
        ],
        [
            'store_name' => '株式会社クリエイティブデザイン',
            'category' => 'IT・Webサービス',
            'address' => '大阪府大阪市中央区難波2-2-2',
            'phone_number' => '06-8765-4321',
            'description' => '最新技術を使ったWebサイトを制作します。Webデザイナー・エンジニアを募集しています。',
            'website' => 'https://example.com/creative',
            'posted_date' => date('Y-m-d H:i:s')
        ],
        [
            'store_name' => '旅する本屋',
            'category' => '小売',
            'address' => '大阪府大阪市天王寺区茶臼山町3-3-3',
            'phone_number' => '06-1122-3344',
            'description' => '世界中の珍しい本を取り揃えています。週末だけのアルバイト募集中。',
            'website' => 'https://example.com/bookstore',
            'posted_date' => date('Y-m-d H:i:s')
        ]
    ];

    // プリペアドステートメントの準備
    $placeholders = implode(', ', array_fill(0, count($insertColumns), '?'));
    $stmt = $conn->prepare("INSERT INTO {$tableName} ({$columnsSqlString}) VALUES ({$placeholders})");

    // 各データをバインドして実行
    foreach ($samples as $sample) {
        $values = [];
        $types = '';
        foreach($insertColumns as $col) {
            $values[] = $sample[$col];
            // データ型に応じてs, i, d, bなどを指定
            $types .= 's'; // 今回は全て文字列として扱う
        }
        $stmt->bind_param($types, ...$values);
        $stmt->execute();
    }
    $stmt->close();
}


/**
 * テーブルから全てのデータを取得します。
 * Fetches all data from the table.
 * @param mysqli $conn データベース接続オブジェクト
 * @param string $tableName テーブル名
 * @return array 取得したデータの配列
 */
function fetchData(mysqli $conn, string $tableName): array
{
    try {
        $tableName = quoteIdentifier($tableName);
        $sql = "SELECT * FROM {$tableName} ORDER BY `posted_date` DESC";
        $result = $conn->query($sql);
        return $result->fetch_all(MYSQLI_ASSOC);
    } catch (Exception $e) {
        error_log('Error fetching data: ' . $e->getMessage());
        $GLOBALS['errorMessage'] = 'データの取得に失敗しました。';
        return [];
    }
}

/**
 * href に埋め込んでよい URL かどうかを判定します。
 * Checks whether a URL is safe to place in an href attribute.
 *
 * htmlspecialchars() は `javascript:alert(1)` のような文字列を
 * そのまま通してしまう（危険な文字を含まないため）。
 * href に入ると値がクリック時に URL として解釈されるので、
 * スキームを http/https に限定する必要がある。
 *
 * @param string $url 判定対象の URL
 * @return bool http または https の絶対 URL であれば true
 */
function isSafeUrl(string $url): bool
{
    $url = trim($url);
    if ($url === '') {
        return false;
    }

    $scheme = parse_url($url, PHP_URL_SCHEME);

    return is_string($scheme) && in_array(strtolower($scheme), ['http', 'https'], true);
}

// --- メイン処理 ---
$errorMessage = null;
$tableData = [];
$conn = connectDatabase($databaseConfig);

if ($conn) {
    if (createTableIfNotExists($conn, $tableSchema)) {
        $tableData = fetchData($conn, $tableSchema['tableName']);
    }
    $conn->close();
}

?>
<!DOCTYPE html>
<html lang="ja">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PHP 電話帳アプリケーション</title>
    <style>
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, "Hiragino Kaku Gothic ProN", "Hiragino Sans", Meiryo, sans-serif;
            line-height: 1.6;
            color: #333;
            background-color: #f4f7f9;
            margin: 0;
            padding: 20px;
        }
        .container {
            max-width: 1200px;
            margin: 0 auto;
            background-color: #fff;
            padding: 20px 30px;
            border-radius: 8px;
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.08);
        }
        h1 {
            color: #2c3e50;
            border-bottom: 2px solid #4a90e2;
            padding-bottom: 10px;
            font-weight: 600;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 20px;
            table-layout: fixed;
        }
        th, td {
            padding: 12px 15px;
            text-align: left;
            border-bottom: 1px solid #ddd;
            word-wrap: break-word;
        }
        thead th {
            background-color: #4a90e2;
            color: #fff;
            font-weight: 600;
        }
        tbody tr:nth-child(even) {
            background-color: #f9f9f9;
        }
        tbody tr:hover {
            background-color: #eaf2fb;
        }
        .error-message {
            background-color: #e74c3c;
            color: white;
            padding: 15px;
            border-radius: 5px;
            margin-bottom: 20px;
        }
        code {
            background-color: #eee;
            padding: 2px 4px;
            border-radius: 3px;
            font-family: "SF Mono", "Consolas", "Menlo", monospace;
        }
        a {
            color: #3498db;
            text-decoration: none;
        }
        a:hover {
            text-decoration: underline;
        }
    </style>
</head>
<body>
    <div class="container">
        <h1>事業所一覧</h1>

        <?php if ($errorMessage): ?>
            <div class="error-message">
                <strong>エラー:</strong> <?php echo htmlspecialchars($errorMessage); ?>
            </div>
        <?php endif; ?>

        <?php if (!$errorMessage && !empty($tableData)): ?>
            <table>
                <thead>
                    <tr>
                        <?php foreach ($tableSchema['columns'] as $column): ?>
                            <th style="width: <?php echo ($column['display'] === '説明・PR') ? '30%' : 'auto'; ?>;"><?php echo htmlspecialchars($column['display']); ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($tableData as $row): ?>
                        <tr>
                            <?php foreach ($tableSchema['columns'] as $colName => $colDetails): ?>
                                <td>
                                    <?php
                                        $rawValue = (string) ($row[$colName] ?? '');
                                        $cellValue = htmlspecialchars($rawValue, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                                        if ($colName === 'website' && isSafeUrl($rawValue)) {
                                            echo '<a href="' . $cellValue . '" target="_blank" rel="noopener noreferrer">' . $cellValue . '</a>';
                                        } else {
                                            echo $cellValue;
                                        }
                                    ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php elseif (!$errorMessage): ?>
            <p>データが見つかりませんでした。データベースの接続情報が正しいか確認してください。</p>
        <?php endif; ?>
    </div>
</body>
</html>
