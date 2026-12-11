<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttendanceExcelMapping extends Model
{
    protected $table = 'attendance_excel_mappings';

    protected $fillable = [
        'company_id',
        'branch_id',
        'department_id',
        'user_id',
        'excel_person_id',
        'excel_name',
        'created_by',
    ];
}
