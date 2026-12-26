<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddFamilyIdToMcpserverOauthCodesTable extends Migration
{
    public function up()
    {
        if (Schema::hasColumn('mcpserver_oauth_codes', 'family_id')) {
            return;
        }

        Schema::table('mcpserver_oauth_codes', function (Blueprint $table) {
            $table->string('family_id', 32)->nullable();
        });
    }

    public function down()
    {
        if (!Schema::hasColumn('mcpserver_oauth_codes', 'family_id')) {
            return;
        }

        Schema::table('mcpserver_oauth_codes', function (Blueprint $table) {
            $table->dropColumn('family_id');
        });
    }
}
