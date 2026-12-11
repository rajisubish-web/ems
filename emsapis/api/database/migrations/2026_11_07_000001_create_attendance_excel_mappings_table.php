<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_excel_mappings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->unsignedBigInteger('user_id');              // EMS employee (users.id)
            $table->string('excel_person_id', 100);             // "Person ID" column in device Excel
            $table->string('excel_name', 150)->nullable();      // "Name" column in device Excel
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique('user_id');
            $table->unique(['company_id', 'excel_person_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_excel_mappings');
    }
};
