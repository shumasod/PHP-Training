<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 修正前は create_table.php というファイル名で
 * class CreateTableNameTable を定義していた。
 *
 * ファイル名について。
 * Laravel はマイグレーションを '*_*.php' の glob で探すので、
 * create_table.php も「拾われる」。
 *
 *     create_table.php                               アンダースコアを含む: はい (拾われる)
 *     createtable.php                                アンダースコアを含む: いいえ (拾われない)
 *     2024_01_01_000000_create_table_name_table.php  アンダースコアを含む: はい (拾われる)
 *
 * 問題はそのあとで、Migrator::resolve() が
 *
 *     Str::studly(implode('_', array_slice(explode('_', $name), 4)))
 *
 * としてファイル名からクラス名を導く点。先頭 4 要素
 * (YYYY, MM, DD, HHMMSS) を捨てる前提なので、
 * タイムスタンプが無いと捨てすぎて空文字になる。
 *
 *     2024_01_01_000000_create_table_name_table.php -> CreateTableNameTable
 *     create_table.php                              -> (空文字)
 *
 * つまり拾われはするがクラスを解決できず、実行できなかった。
 * 実行順もファイル名のソート順で決まるため、タイムスタンプが
 * 無いと他のマイグレーションとの前後関係が定まらない。
 *
 * クラス名について。
 * Laravel 8 以降はクラス名を書かず無名クラスを返す形が推奨。
 * クラス名を付けると、他のマイグレーションと名前が衝突したときに
 * Cannot declare class で落ちる。無名クラスなら上の名前導出も
 * 使われないので、ファイル名との食い違いも起きない。
 *
 * 同じディレクトリの 2024_01_01_000000_import_sql_data.php は
 * 既にこの形に直してあり、このファイルだけが残っていた。
 *
 * テーブル名とカラムについて。
 * 'table_name' という名前と id / timestamps だけの定義は
 * 元のままにしている。これは何を作るかという設計の話で、
 * ファイル名とクラス定義の問題とは別に判断すべきもの。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('table_name', function (Blueprint $table): void {
            $table->id();
            // 他のカラムが必要ない場合はここで定義する必要はありません
            $table->timestamps(); // created_at と updated_at カラムを作成
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('table_name');
    }
};
