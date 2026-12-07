<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

/**
 * フォームリクエスト用のユーティリティトレイト
 * 
 * 画面やコンテキストに応じたバリデーションルールを管理します
 */
trait FormRequestTrait
{
    /**
     * バリデーションルールのコンテキストを保持
     *
     * @var string|null
     */
    protected $validationContext = null;

    /**
     * バリデーションコンテキストを設定する
     *
     * @param string $context
     * @return $this
     */
    public function setValidationContext(string $context)
    {
        $this->validationContext = $context;
        return $this;
    }

    /**
     * 現在のコンテキストに基づいてバリデーションルールを取得する
     *
     * @return array
     */
    public function rules()
    {
        // コンテキストに基づいたメソッド名を生成
        $methodName = 'rulesFor' . ucfirst($this->validationContext ?: 'Default');
        
        // メソッドが存在する場合は呼び出し、存在しない場合はデフォルトルールを使用
        if (method_exists($this, $methodName)) {
            return $this->mergeCommonRules($this->$methodName());
        }
        
        return $this->mergeCommonRules($this->rulesForDefault());
    }

    /**
     * 共通のバリデーションルールを定義
     *
     * @return array
     */
    protected function commonRules()
    {
        return [
            // すべての画面で共通して使用するルールをここに定義
            //
            // 修正前はここに 'csrf_token' => ['required'] があった。
            // Laravel の CSRF トークンはフィールド名が _token で、
            // 検証は VerifyCsrfToken ミドルウェアが行う。
            // FormRequest 側で 'csrf_token' を必須にすると、
            // そんなフィールドは送られてこないので
            // すべてのリクエストがバリデーションエラーになる。
        ];
    }

    /**
     * 一意性を要求するメールアドレスのルール
     *
     * StoreUserRequest から呼ばれているが、修正前のトレイトには
     * 定義が無く Call to undefined method で落ちていた。
     *
     * 除外するレコードは引数で受け取る。
     *
     * 修正前はこう書いていた。
     *
     *     Rule::unique('users', 'email')->ignore($this->user()?->getKey()),
     *
     * これは「ログイン中のユーザー」と「更新しようとしているレコード」を
     * 同じものとして扱っている。自分のプロフィールを更新する場面では
     * 正しいが、それ以外では間違う。
     *
     * 新規作成の場合 (StoreUserRequest はまさにこれ) は、
     * $this->user() は作成を行っている管理者であって、
     * 作られるレコードではない。つまり「管理者自身の行」が
     * 重複判定から除外されるので、管理者と同じメールアドレスを持つ
     * 別アカウントを作れてしまう。
     *
     *   前提: id=1 が admin@example.com、ログイン中の管理者も id=1
     *
     *   修正前 (ignore=1):
     *     新規作成で email=admin@example.com -> 検証を通る (重複が作れてしまう)
     *     新規作成で email=taro@example.com  -> 弾かれる
     *
     *   修正後 (新規作成では ignore を付けない):
     *     新規作成で email=admin@example.com -> 弾かれる (正しい)
     *     新規作成で email=taro@example.com  -> 弾かれる
     *
     *   修正後 (自分のレコードの更新で ignore=1 を明示):
     *     id=1 の更新で email=admin@example.com -> 検証を通る (自分なので正しい)
     *
     * メールアドレスが重複すると、ログインやパスワード再設定が
     * 「どちらのアカウントか」を決められなくなる。
     *
     * 管理者が他人のレコードを更新する場合も同じで、渡すべきなのは
     * 更新対象の主キーであって $this->user() ではない。
     *
     * @param int|string|null $ignoreKey 重複判定から除外する主キー。
     *                                   新規作成では渡さない (null)。
     * @return array<int, mixed>
     */
    protected function uniqueEmailRule($ignoreKey = null)
    {
        $unique = Rule::unique('users', 'email');

        if ($ignoreKey !== null) {
            $unique->ignore($ignoreKey);
        }

        return [
            'required',
            'string',
            'email:rfc',
            'max:255',
            $unique,
        ];
    }

    /**
     * 任意入力のメールアドレスのルール
     *
     * StoreEmailRequest から呼ばれているが、修正前のトレイトには
     * 定義が無く Call to undefined method で落ちていた。
     *
     * @return array<int, string>
     */
    protected function nullableEmailRule()
    {
        return [
            'nullable',
            'string',
            'email:rfc',
            'max:255',
        ];
    }

    /**
     * 共通ルールと特定のコンテキストルールをマージする
     *
     * @param array $contextRules
     * @return array
     */
    protected function mergeCommonRules(array $contextRules)
    {
        return array_merge($this->commonRules(), $contextRules);
    }

    /**
     * デフォルトのバリデーションルール
     * これはコンテキストが設定されていない場合に使用される
     *
     * @return array
     */
    protected function rulesForDefault()
    {
        return [];
    }

    /**
     * 画面A用のバリデーションルールを作成する
     *
     * @return array
     */
    protected function rulesForScreenA()
    {
        return [
            'email' => [
                'nullable',
                'email:rfc,dns',
                'max:255',
            ],
            'name' => [
                'nullable',
                'string',
                'max:100',
            ],
            // 他の画面A用のルールを追加できます
        ];
    }

    /**
     * 画面B用のバリデーションルールを作成する
     *
     * @return array
     */
    protected function rulesForScreenB()
    {
        return [
            'email' => [
                'required',
                'email:rfc,dns',
                'unique:users,email',
                'max:255',
            ],
            'name' => [
                'required',
                'string',
                'max:100',
            ],
            'password' => [
                'required',
                'string',
                'min:8',
                'confirmed',
            ],
            // 他の画面B用のルールを追加できます
        ];
    }

    /**
     * 画面C用のバリデーションルール（新しく追加）
     *
     * @return array
     */
    protected function rulesForScreenC()
    {
        return [
            'email' => [
                'required',
                'email:rfc,dns',
                'exists:users,email',
                'max:255',
            ],
            // 他の画面C用のルールを追加できます
        ];
    }

    /**
     * カスタムバリデーションメッセージを定義する
     *
     * @return array
     */
    public function messages()
    {
        return array_merge($this->commonMessages(), $this->contextMessages());
    }

    /**
     * 共通のバリデーションメッセージを定義
     *
     * @return array
     */
    protected function commonMessages()
    {
        return [
            'required' => ':attributeは必須項目です。',
            'email' => ':attributeは有効なメールアドレス形式で入力してください。',
            'max' => ':attributeは:max文字以内で入力してください。',
            'min' => ':attributeは:min文字以上で入力してください。',
            'unique' => 'この:attributeはすでに使用されています。',
            'confirmed' => ':attributeが確認用と一致しません。',
            'exists' => '指定された:attributeは存在しません。',
        ];
    }

    /**
     * コンテキスト固有のバリデーションメッセージを定義
     *
     * @return array
     */
    protected function contextMessages()
    {
        // コンテキストに基づいたメソッド名を生成
        $methodName = 'messagesFor' . ucfirst($this->validationContext ?: 'Default');
        
        // メソッドが存在する場合は呼び出し、存在しない場合は空の配列を返す
        if (method_exists($this, $methodName)) {
            return $this->$methodName();
        }
        
        return [];
    }

    /**
     * 画面A用のカスタムバリデーションメッセージ
     *
     * @return array
     */
    protected function messagesForScreenA()
    {
        return [
            'email.email' => 'メールアドレスの形式が正しくありません。',
            // 他の画面A用のカスタムメッセージを追加できます
        ];
    }

    /**
     * 画面B用のカスタムバリデーションメッセージ
     *
     * @return array
     */
    protected function messagesForScreenB()
    {
        return [
            'email.required' => 'メールアドレスは必ず入力してください。',
            'email.unique' => 'このメールアドレスは既に登録されています。',
            'password.min' => 'パスワードは8文字以上で設定してください。',
            // 他の画面B用のカスタムメッセージを追加できます
        ];
    }

    /**
     * 属性名のカスタマイズ
     *
     * @return array
     */
    public function attributes()
    {
        return [
            'email' => 'メールアドレス',
            'name' => '氏名',
            'password' => 'パスワード',
            'password_confirmation' => 'パスワード（確認用）',
            // 他の属性名を追加できます
        ];
    }

    /**
     * バリデーション前の処理
     *
     * @return void
     */
    protected function prepareForValidation()
    {
        // 入力データの前処理を行うことができます
        if ($this->has('email')) {
            $this->merge([
                'email' => strtolower($this->input('email')),
            ]);
        }
    }

    /**
     * バリデーション後の処理
     *
     * @return void
     */
    protected function afterValidation()
    {
        // バリデーション後の処理を行うことができます
    }
}
