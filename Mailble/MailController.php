<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Mail\NotificationMail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class MailController extends Controller
{
    public function send(Request $request): JsonResponse
    {
        // 入力の検証。
        //
        // recipient_email を受け取らなくなった点が本質的な変更。
        //
        // 修正前はリクエストの recipient_email をそのまま Mail::to() に
        // 渡していた。形式の検証 (email:rfc, max:255) は入っていたが、
        // 「正しい形式のアドレスなら誰にでも送れる」ことは変わらない。
        // ルート側に auth も無いので、
        //
        //     POST /mail/send
        //     recipient_email=victim@example.com&name=...&title=...&body=...
        //
        // を投げるだけで、このアプリのドメインと SMTP アカウントを使って
        // 任意の宛先へ任意の本文を送れた。オープンリレーそのもので、
        // 迷惑メールやフィッシングの踏み台にされると
        // 送信ドメインの評価が落ち、SMTP プロバイダから止められる。
        //
        // 以前の修正でこの問題はコメントに書いたものの、
        // 「要件次第」として実際には直していなかった。ここで直す。
        //
        // 宛先はサーバ側で決める。
        // notification.blade.php が本文に「送信者情報」を出していることから、
        // これは利用者が送り、サイト運営者が受け取る問い合わせ系の通知。
        // 送信先は設定から読む。
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'body'  => ['required', 'string', 'max:5000'],
            'name'  => ['required', 'string', 'max:100'],
        ]);

        // 送信先が設定されていなければ送らない。
        //
        // 「設定が無いからとりあえずどこかに送る」という既定値を置くと、
        // 設定漏れに気付かないまま意図しない宛先へ送り続けることになる。
        // 推測できる既定値 (admin@... など) も置かない。
        $recipient = config('mail.notification_to');
        if (!is_string($recipient) || $recipient === '') {
            Log::error('通知メールの送信先が設定されていません (mail.notification_to)');

            return response()->json([
                'message' => 'メール送信の設定が未完了です。',
            ], 503);
        }

        // 利用者本人に送る仕様にする場合は、ルートに 'auth' を付けたうえで
        //
        //     $recipient = $request->user()->email;
        //
        // とする。いずれにしてもリクエストの値は使わない。

        try {
            $mailData = [
                'title' => $validated['title'],
                'body'  => $validated['body'],
                'name'  => $validated['name'],
            ];

            Mail::to($recipient)
                ->send(new NotificationMail($mailData));

            return response()->json([
                'message' => 'メールを送信しました。'
            ], 200);

        } catch (Throwable $e) {
            // 例外メッセージをレスポンスに含めない。
            //
            // 修正前は 'error' => $e->getMessage() を返していた。
            // SMTP の例外メッセージにはホスト名・ポート・認証方式・
            // 認証失敗の理由などが含まれるため、
            // 攻撃者にメール基盤の構成を教えることになる。
            //
            // 詳細はログに残し、レスポンスには追跡用の ID だけ返す。
            $errorId = bin2hex(random_bytes(8));

            Log::error('メール送信に失敗しました', [
                'error_id' => $errorId,
                'error'    => $e->getMessage(),
                'trace'    => $e->getTraceAsString(),
            ]);

            return response()->json([
                'message'  => 'メール送信に失敗しました。',
                'error_id' => $errorId,
            ], 500);
        }
    }
}
