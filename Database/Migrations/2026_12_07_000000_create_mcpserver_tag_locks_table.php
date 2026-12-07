<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

class CreateMcpserverTagLocksTable extends Migration
{
    public function up()
    {
        Schema::create('mcpserver_tag_locks', function (Blueprint $table) { $table->unsignedInteger('id')->primary(); });
        DB::table('mcpserver_tag_locks')->insert(['id' => 1]);
    }

    public function down() { Schema::dropIfExists('mcpserver_tag_locks'); }
}
