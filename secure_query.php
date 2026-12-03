<?php

declare(strict_types=1);

// 環境変数からデータベース接続情報を取得する。
//
// 修正前はプレースホルダを既定値にしていた。
//
//     $host = getenv('DB_HOST') ?: 'your_host';
//     $password = getenv('DB_PASSWORD') ?: 'your_password';
//
// 環境変数を設定し忘れると、この値のまま接続を試みる。
//
//     $ php -r '$password = getenv("DB_PASSWORD") ?: "your_password";
//               $host = getenv("DB_HOST") ?: "your_host";
//               printf("host=%s password=%s\n", $host, $password);'
//     host=your_host password=your_password
//
// 「設定が無いのでとりあえずこの値で繋ぐ」という挙動は、
// 設定漏れを接続エラーとして遅れて知ることになり、
// しかも原因が分かりにくい。
// 必要な環境変数が無ければその場で止める。
$required = ['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'];
$config = [];
$missing = [];
foreach ($required as $key) {
    $value = getenv($key);
    if ($value === false || $value === '') {
        $missing[] = $key;
        continue;
    }
    $config[$key] = $value;
}

if ($missing !== []) {
    // 足りない「変数名」は出すが、値は一切出さない。
    error_log('DB 接続情報が設定されていません: ' . implode(', ', $missing));
    http_response_code(500);
    echo 'データベースの設定が未完了です。', PHP_EOL;

    // exit('文字列') は終了コード 0 になる。
    // 設定不備で「正常終了」を返すと、呼び出し元のスクリプトや
    // バッチが成功したものとして次へ進んでしまう。
    exit(1);
}

$host = $config['DB_HOST'];
$dbname = $config['DB_NAME'];
$user = $config['DB_USER'];
$password = $config['DB_PASSWORD'];
$charset = 'utf8mb4'; // 文字セットを明示的に指定（SQLインジェクション対策の一部）

try {
    // PDOインスタンス作成時にDSNに文字セットを指定
    // エラーモードを例外発生に設定
    $dsn = "mysql:host=$host;dbname=$dbname;charset=$charset";
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, // エラー時に例外をスロー
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, // デフォルトのフェッチモードを連想配列に
        PDO::ATTR_EMULATE_PREPARES => false, // エミュレートされたプリペアドステートメントを無効化
        PDO::MYSQL_ATTR_FOUND_ROWS => true, // 更新された行数ではなく、マッチした行数を返す
        PDO::ATTR_PERSISTENT => false // 永続的接続を無効化（必要に応じて変更可）
    ];
    
    $pdo = new PDO($dsn, $user, $password, $options);
    
    // 検索するメールアドレスを適切に設定（ユーザー入力から取得する場合は適切なバリデーションが必要）
    $email = 'example@example.com';  // 実際には適切な入力値またはバリデーションされた値を使用
    
    // プリペアドステートメントを使用してSQLインジェクションを防止
    $stmt = $pdo->prepare('SELECT * FROM sims WHERE users_email = :email LIMIT 100');
    
    // パラメータをバインド（型を明示的に指定）
    $stmt->bindValue(':email', $email, PDO::PARAM_STR);
    
    // クエリを実行
    $stmt->execute();
    
    // 結果を取得（安全のため結果セットのサイズを制限）
    $results = $stmt->fetchAll();
    
    // 結果を出力（実際のアプリでは適切なエスケープ処理を行う）
    if (count($results) > 0) {
        // 機密情報をログに出力しないよう注意
        echo "検索結果: " . count($results) . "件\n";
        
        // 機密データの出力前に適切にフィルタリングまたはエスケープ
        foreach ($results as $row) {
            // 実際のアプリケーションでは、htmlspecialchars等でエスケープ
            echo "ID: " . htmlspecialchars($row['id'] ?? 'N/A') . "\n";
            // メールアドレスなど機密情報は必要に応じて一部をマスク
        }
    } else {
        echo "該当するレコードが見つかりませんでした。\n";
    }
    
    // 接続を明示的に閉じる（ガベージコレクションでも自動的に閉じられるが、明示的な方が良い）
    $pdo = null;
    $stmt = null;
    
} catch (PDOException $e) {
    // エラーログに記録（本番環境では詳細なエラーメッセージを出力しない）
    error_log('データベースエラー: ' . $e->getMessage());
    
    // ユーザーに表示するエラーメッセージ（詳細なエラー情報は含めない）
    echo 'システムエラーが発生しました。管理者にお問い合わせください。';
    
    // デバッグ時のみ詳細エラーを表示（本番環境では削除または無効化）
    //
    // 修正前は例外メッセージを素のまま HTML に埋めていた。
    //
    //     echo '<pre>デバッグ情報: ' . $e->getMessage() . '</pre>';
    //
    // 例外メッセージは PDO とドライバが組み立てる文字列で、
    // クエリ本文やパラメータの一部が混ざる。
    // HTML として解釈される文字が入れば、そのまま出てしまう。
    //
    //   未エスケープ: <pre>デバッグ情報: SQLSTATE[HY000]
    //                 <img src=x onerror=alert(1)> near "users_email"</pre>
    //   エスケープ後: <pre>デバッグ情報: SQLSTATE[HY000]
    //                 &lt;img src=x onerror=alert(1)&gt; near &quot;users_email&quot;</pre>
    //
    // このファイルの $email は固定値なので今すぐ悪用できる形では
    // ないが、「デバッグ出力はエスケープしなくてよい」という例を
    // 残すとそのまま真似される。
    if (getenv('APP_DEBUG') === 'true') {
        echo '<pre>デバッグ情報: '
            . htmlspecialchars($e->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '</pre>';
    }
    
    exit; // エラー発生時は処理を終了
}
?>
