<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Validator;

// 初期クレジット。4 箇所に 1000 が直書きされていたのをまとめた。
const INITIAL_CREDITS = 1000;

// 1 回の発射にかかるクレジットと、各ポケットの払い出し。
//
// Game/Pachinko.tsx の GAME_CONFIG と同じ値。
//
//     LAUNCH_COST:   10
//     POCKET_VALUES: [50, 100, 500, 100, 50]
//
// 「いくら引いていくら払うか」はサーバだけが知っていればよい値なので、
// クライアントから受け取らずここに置く。
const LAUNCH_COST = 10;
const POCKET_VALUES = [50, 100, 500, 100, 50];

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

Route::middleware(['api', 'throttle:api'])->group(function () {
    
    // クレジット情報を取得
    Route::get('/credits', function (Request $request) {
        // セッションまたはデータベースからクレジットを取得
        $credits = Session::get('user_credits', INITIAL_CREDITS);

        // session_id はレスポンスに含めない。
        //
        // セッション ID は Cookie で HttpOnly / Secure を付けて運ぶもので、
        // JSON の本文に入れるとその保護が意味を失う。
        // ページに XSS が 1 つでもあれば JavaScript から読めてしまうし、
        // レスポンスがプロキシや CDN のログに残れば、そこからも漏れる。
        return response()->json([
            'credits' => $credits,
        ]);
    });

    // 発射する（サーバが残高と抽選を持つ）
    //
    // 修正前はここに /update-credits があり、クライアントが送ってきた
    // 残高をそのまま採用していた。
    //
    //     Route::post('/update-credits', function (Request $request) {
    //         $validator = Validator::make($request->all(), [
    //             'credits' => 'required|integer|min:0|max:999999'
    //         ]);
    //         ...
    //         Session::put('user_credits', $request->input('credits'));
    //
    // 検証は「0〜999999 の整数か」しか見ていないので、
    //
    //     curl -X POST /api/update-credits -d 'credits=999999'
    //
    // を投げるだけで残高を最大にできた。ゲームを一度もプレイせずに済む。
    //
    // この問題はコメントで指摘されていたが「学習用サンプルとして
    // この形を残している」として実際には直っていなかった。
    // Game/Pachinko.tsx は fetch を一度も呼んでおらず、
    // このルート群を叩いているクライアントはリポジトリ内に無いため、
    // 互換性を壊さずに直せる。
    //
    // クライアントから受け取るのは「発射した」という事実だけ。
    // 残高の計算と抽選はサーバが行う。
    Route::post('/launch', function (Request $request) {
        $credits = (int) Session::get('user_credits', INITIAL_CREDITS);

        if ($credits < LAUNCH_COST) {
            return response()->json([
                'success' => false,
                'message' => 'クレジットが足りません。',
                'credits' => $credits,
            ], 409);
        }

        // 抽選をサーバで行う。
        //
        // random_int() を使うのは、rand() が線形合同法で、
        // いくつか出力を観測すると次の値を予測できるため。
        // 当たり判定を先読みされると抽選の意味が無くなる。
        $pocketIndex = random_int(0, count(POCKET_VALUES) - 1);
        $payout = POCKET_VALUES[$pocketIndex];

        $credits = $credits - LAUNCH_COST + $payout;
        Session::put('user_credits', $credits);

        // 統計もサーバが算出した値で更新する。
        $stats = Session::get('game_stats', [
            'total_games' => 0,
            'total_score' => 0,
            'highest_score' => 0,
            'pocket_hits' => [0, 0, 0, 0, 0],
        ]);
        $stats['total_games']++;
        $stats['total_score'] += $payout;
        $stats['highest_score'] = max($stats['highest_score'], $payout);
        $stats['pocket_hits'][$pocketIndex]++;
        Session::put('game_stats', $stats);

        $gameLog = Session::get('game_log', []);
        $gameLog[] = [
            'timestamp'    => now()->toISOString(),
            'action'       => 'launch',
            'cost'         => LAUNCH_COST,
            'pocket_index' => $pocketIndex,
            'payout'       => $payout,
            'credits'      => $credits,
        ];
        Session::put('game_log', array_slice($gameLog, -100));

        return response()->json([
            'success'      => true,
            'pocket_index' => $pocketIndex,
            'payout'       => $payout,
            'credits'      => $credits,
        ]);
    });

    // 旧 /update-credits は残高をクライアントに決めさせる作りだったため
    // 廃止した。古いクライアントが残っていた場合に黙って成功させず、
    // 410 を返して移行先を伝える。
    Route::post('/update-credits', function () {
        return response()->json([
            'success' => false,
            'message' => 'このエンドポイントは廃止されました。POST /api/launch を使用してください。',
        ], 410);
    });

    // 旧 /record-score も廃止した。
    //
    // 修正前はスコア・倍率・ポケット番号をクライアントから受け取って
    // そのまま統計に積んでいた。
    //
    //     'score' => 'required|integer|min:0',
    //     'multiplier' => 'required|integer|min:1',
    //     'pocket_index' => 'required|integer|min:0|max:4'
    //
    // 範囲しか見ていないので、好きなスコアを好きな回数送れる。
    // 統計やランキングに使うなら、サーバ側で抽選して算出した値を
    // 記録しなければ意味がない。
    // 統計の更新は /launch が行う。
    Route::post('/record-score', function () {
        return response()->json([
            'success' => false,
            'message' => 'このエンドポイントは廃止されました。統計は POST /api/launch が更新します。',
        ], 410);
    });

    // ゲーム統計を取得
    Route::get('/game-stats', function () {
        $stats = Session::get('game_stats', [
            'total_games' => 0,
            'total_score' => 0,
            'highest_score' => 0,
            'pocket_hits' => [0, 0, 0, 0, 0]
        ]);
        
        $gameLog = Session::get('game_log', []);
        
        return response()->json([
            'stats' => $stats,
            'recent_games' => array_slice($gameLog, -10) // 最新10件
        ]);
    });

    // ゲームをリセット
    Route::post('/reset-game', function () {
        Session::forget(['user_credits', 'game_stats', 'game_log']);
        Session::put('user_credits', INITIAL_CREDITS); // 初期クレジットにリセット
        
        return response()->json([
            'success' => true,
            'message' => 'Game reset successfully',
            'credits' => INITIAL_CREDITS
        ]);
    });

    // デイリーボーナス（簡単な実装例）
    Route::post('/daily-bonus', function () {
        $today = now()->format('Y-m-d');

        // 受け取り済みの日付を「先に」書いてから付与額を決める。
        //
        // 修正前は
        //     if ($lastBonus !== $today) { ... Session::put('last_bonus_date', $today); }
        // という順序だった。判定してから書き込むまでに隙があるため、
        // 同時に 2 本のリクエストを投げると両方が「まだ受け取っていない」と
        // 判定し、ボーナスを 2 回受け取れる。
        //
        // なお、セッションはリクエストごとに読み書きされるだけで
        // 排他制御を持たない。本来は
        //   - ユーザー単位の行ロック (SELECT ... FOR UPDATE)
        //   - (user_id, bonus_date) への UNIQUE 制約
        // のようにデータベース側で一意性を保証する。
        // ここでは学習用サンプルとして順序だけを直している。
        if (Session::get('last_bonus_date') === $today) {
            return response()->json([
                'success' => true,
                'bonus_received' => false,
                'message' => 'Daily bonus already claimed today'
            ]);
        }

        Session::put('last_bonus_date', $today);

        // rand() ではなく random_int() を使う。
        // rand() は線形合同法で、いくつか出力を観測すると次の値を予測できる。
        // ボーナス額程度なら実害は小さいが、
        // 抽選や当たり判定に同じ書き方を持ち込むと結果を先読みされる。
        $bonusAmount = random_int(50, 200);

        $newCredits = Session::get('user_credits', INITIAL_CREDITS) + $bonusAmount;
        Session::put('user_credits', $newCredits);

        return response()->json([
            'success' => true,
            'bonus_received' => true,
            'bonus_amount' => $bonusAmount,
            'new_credits' => $newCredits
        ]);
    });
});

// 認証が必要なルート（オプション）
Route::middleware(['auth:sanctum'])->group(function () {
    
    // ユーザープロフィール更新
    Route::post('/profile', function (Request $request) {
        $user = $request->user();
        
        $validator = Validator::make($request->all(), [
            'nickname' => 'string|max:20',
            'favorite_pocket' => 'integer|min:0|max:4'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 400);
        }

        // プロフィール更新ロジック
        // ...

        return response()->json([
            'success' => true,
            'user' => $user
        ]);
    });
});