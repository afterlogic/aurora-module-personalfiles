<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

class CreatePersonalFilesTrashCleanupTable extends Migration
{
    public function up()
    {
        Capsule::schema()->create('personal_files_trash_cleanup', function (Blueprint $table) {
            $table->unsignedInteger('UserId')->primary();
            $table->longText('Items');
            $table->string('StagingName', 64);
            $table->foreign('UserId')->references('Id')->on('core_users')->onDelete('cascade');
        });
    }

    public function down()
    {
        Capsule::schema()->dropIfExists('personal_files_trash_cleanup');
    }
}
