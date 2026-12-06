<?php

require_once __DIR__ . '/Logger.php';

// ====================================================================
// 4. InputValidator クラス（フェーズ3：予防システム）
// ====================================================================

/**
 * InputValidator.php - 共通バリデーションクラス
 * 型安全性を保証する汎用バリデーター
 */
class InputValidator
{
    /** パスワードの最小文字数（バイト数ではなく文字数で数える） */
    private const PASSWORD_MIN_CHARS = 8;

    /**
     * パスワードの最大バイト数。
     *
     * password_hash() の PASSWORD_DEFAULT は bcrypt で、
     * 73 バイト目以降を黙って切り捨てるため、その境界に合わせる。
     */
    private const PASSWORD_MAX_BYTES = 72;

    /** メールアドレスの最大バイト数（RFC 5321 の上限に合わせる） */
    private const EMAIL_MAX_BYTES = 254;

    private static $errorMessages = [
        'null' => 'ユーザーIDが設定されていません',
        'empty' => 'ユーザーIDが空です',
        'non_numeric' => 'ユーザーIDは数値である必要があります',
        'negative' => 'ユーザーIDは正の整数である必要があります',
        'too_large' => 'ユーザーIDが範囲外です',
        'invalid_format' => 'ユーザーIDの形式が正しくありません'
    ];
    
    /**
     * ユーザーIDの厳密なバリデーション
     */
    public static function validateUserId($userId, bool $allowNull = false): int
    {
        // null チェック
        //
        // 注意: $allowNull のとき 0 を返しているが、
        // このクラスは他の経路で「0 以下は不正」として例外を投げる。
        // つまり戻り値の 0 は「ID なし」を表す特別な値であり、
        // 呼び出し側は 0 を実在の ID として扱ってはいけない。
        if (is_null($userId)) {
            if ($allowNull) {
                return 0;
            }
            throw new InvalidArgumentException(self::$errorMessages['null']);
        }

        // 空文字チェック
        //
        // 修正前は
        //     if ($userId === '' || $userId === '0')
        // と、文字列 '0' も「空」として扱っていた。
        // '0' は空ではなく「0 という値」なので、返すべきメッセージは
        // 「空です」ではなく「正の整数である必要があります」。
        // 判定自体は validateIntUserId() の $userId <= 0 が行うので、
        // ここでは '0' を特別扱いせず素通しし、型別処理へ渡す。
        if ($userId === '') {
            throw new InvalidArgumentException(self::$errorMessages['empty']);
        }

        // bool は is_int() にも is_string() にも該当せず、
        // 修正前は最後の invalid_format まで落ちていた。
        // true が 1 に化けるのを防ぐため明示的に弾く。
        if (is_bool($userId)) {
            throw new InvalidArgumentException(self::$errorMessages['invalid_format']);
        }

        // 型別処理
        if (is_string($userId)) {
            return self::validateStringUserId($userId);
        }
        
        if (is_int($userId)) {
            return self::validateIntUserId($userId);
        }
        
        if (is_float($userId)) {
            return self::validateFloatUserId($userId);
        }
        
        throw new InvalidArgumentException(self::$errorMessages['invalid_format']);
    }
    
    /**
     * 文字列型ユーザーIDのバリデーション
     */
    private static function validateStringUserId(string $userId): int
    {
        $trimmed = trim($userId);
        
        if (!ctype_digit($trimmed)) {
            throw new InvalidArgumentException(self::$errorMessages['non_numeric']);
        }
        
        $intValue = (int) $trimmed;
        return self::validateIntUserId($intValue);
    }
    
    /**
     * 整数型ユーザーIDのバリデーション
     */
    private static function validateIntUserId(int $userId): int
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException(self::$errorMessages['negative']);
        }
        
        if ($userId > 2147483647) {
            throw new InvalidArgumentException(self::$errorMessages['too_large']);
        }
        
        return $userId;
    }
    
    /**
     * 浮動小数点型ユーザーIDのバリデーション
     */
    private static function validateFloatUserId(float $userId): int
    {
        if ($userId != floor($userId)) {
            throw new InvalidArgumentException(self::$errorMessages['invalid_format']);
        }
        
        $intValue = (int) $userId;
        return self::validateIntUserId($intValue);
    }
    
    /**
     * 安全なバリデーション（例外を投げない）
     */
    public static function validateUserIdSafe($userId): ?int
    {
        try {
            return self::validateUserId($userId);
        } catch (Exception $e) {
            Logger::warning('User ID validation failed: ' . $e->getMessage());
            return null;
        }
    }
    
    /**
     * 複数のユーザーIDを一括バリデーション
     */
    public static function validateUserIds(array $userIds): array
    {
        $validIds = [];
        $errors = [];
        
        foreach ($userIds as $index => $userId) {
            try {
                $validIds[] = self::validateUserId($userId);
            } catch (Exception $e) {
                $errors[$index] = $e->getMessage();
            }
        }
        
        return [
            'valid_ids' => $validIds,
            'errors' => $errors
        ];
    }
    
    /**
     * メールアドレスのバリデーション
     */
    public static function validateEmail(string $email): string
    {
        $email = trim($email);
        
        if (empty($email)) {
            throw new InvalidArgumentException('メールアドレスが入力されていません');
        }

        // 上限を設ける。
        //
        // 修正前は長さを見ていなかった。filter_var は形式しか見ないので、
        // 数千文字のアドレスでも通る。保存先の列が VARCHAR(255) なら
        // そこで切られるか、厳格モードならエラーになる。
        // 検証を通った値がそのまま保存できるようにしておく。
        if (strlen($email) > self::EMAIL_MAX_BYTES) {
            throw new InvalidArgumentException(
                sprintf('メールアドレスは%dバイト以内である必要があります', self::EMAIL_MAX_BYTES)
            );
        }
        
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('メールアドレスの形式が正しくありません');
        }
        
        return $email;
    }
    
    /**
     * パスワードの強度チェック
     */
    public static function validatePassword(string $password): string
    {
        // 下限は「文字数」で数える。
        //
        // 修正前は strlen() だった。strlen() はバイト数を返すので、
        // メッセージの「8文字以上」と判定が食い違っていた。
        //
        //   Aa1あああ   mb_strlen=6 文字 / strlen=12 バイト -> 通った
        //   Aa1あ       mb_strlen=4 文字 / strlen=6 バイト  -> 弾かれた
        //
        // 6 文字のパスワードが「8文字以上」の検査を通っていた。
        if (mb_strlen($password) < self::PASSWORD_MIN_CHARS) {
            throw new InvalidArgumentException(
                sprintf('パスワードは%d文字以上である必要があります', self::PASSWORD_MIN_CHARS)
            );
        }

        // 上限は「バイト数」で数える。
        //
        // 修正前は上限が無かった。2 つの問題がある。
        //
        // 1. bcrypt は 72 バイトで切り捨てる
        //
        //    password_hash() の PASSWORD_DEFAULT は bcrypt で、
        //    73 バイト目以降を黙って捨てる。そのため 72 バイトを
        //    超えるパスワードは、先頭 72 バイトが同じなら
        //    別のパスワードでも認証を通る。
        //
        //      $ php -r '$a = str_repeat("A", 72) . "a1";
        //                $b = str_repeat("A", 72) . "a1" . "XXXXXXXXXXXXXXXXXXXX";
        //                var_dump(password_verify($b, password_hash($a, PASSWORD_DEFAULT)));'
        //      bool(true)
        //
        //    長いパスフレーズを設定した利用者は、実際には先頭 72 バイト
        //    しか守られていないことに気付けない。
        //
        // 2. 上限が無いと巨大な入力をそのまま処理してしまう
        //
        //    修正前は 1.2MB のパスワードも検査を通っていた。
        //    bcrypt は 72 バイトしか見ないので計算量は増えないが、
        //    Argon2 などに切り替えた時点で、長い入力を送り続ける
        //    だけでサーバの CPU を奪える。
        //
        // 72 バイトを超えるパスフレーズを受け付けたい場合は、
        // password_hash() へ渡す前に
        //   base64_encode(hash('sha256', $password, true))
        // のように固定長へ畳む（事前ハッシュ）必要がある。
        // ここでは挙動を分かりやすくするため上限で弾く。
        if (strlen($password) > self::PASSWORD_MAX_BYTES) {
            throw new InvalidArgumentException(
                sprintf(
                    'パスワードは%dバイト以内である必要があります（bcrypt の上限）',
                    self::PASSWORD_MAX_BYTES
                )
            );
        }
        
        if (!preg_match('/[A-Z]/', $password)) {
            throw new InvalidArgumentException('パスワードには大文字を含める必要があります');
        }
        
        if (!preg_match('/[a-z]/', $password)) {
            throw new InvalidArgumentException('パスワードには小文字を含める必要があります');
        }
        
        if (!preg_match('/[0-9]/', $password)) {
            throw new InvalidArgumentException('パスワードには数字を含める必要があります');
        }
        
        return $password;
    }
}
