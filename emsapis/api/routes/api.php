<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\ManageUserController;
use App\Http\Controllers\Api\UserLogController;
use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\CompanyController;
use App\Http\Controllers\Api\BranchController;
use App\Http\Controllers\Api\GetdataController;
use App\Http\Controllers\Api\DepartmentController;
use App\Http\Controllers\Api\AttendanceReportController;
use App\Http\Controllers\Api\AttendanceLogsController;
use App\Http\Controllers\Api\MyAttendanceController;
use App\Http\Controllers\Api\MyLeaveController;
use App\Http\Controllers\Api\MyProfileController;
use App\Http\Controllers\Api\MyDocumentsController;
use App\Http\Controllers\Api\AdminLeaveController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\UserTypeController;
use App\Http\Controllers\Api\HolidayController;
use App\Http\Controllers\Api\AdminDocumentsController;
use App\Http\Controllers\Api\TaskController;
use App\Http\Controllers\Api\MyTaskController;
use App\Http\Controllers\Api\TicketController; 
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\MyTicketController;
use App\Http\Controllers\Api\EnergyDeviceController;
use App\Http\Controllers\Api\MilestoneController;
use App\Http\Controllers\Api\UserAssignmentController;
use App\Http\Controllers\Api\EmployeeDepartmentAuthController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PlanController;
use App\Http\Controllers\Api\AdminPaymentOrderController;
use App\Http\Controllers\Api\FileController;
use App\Http\Controllers\Api\AttendanceImportController;



// ✅ Login now handled by EmployeeDepartmentAuthController (replaces old AuthController).
// Keep ->name('login'): Laravel looks up route('login') for unauthenticated requests.
Route::post('/login', [EmployeeDepartmentAuthController::class, 'login'])->name('login');
Route::get('/getdata', [GetdataController::class, 'getdata']);
Route::get('/usertypes', [UserTypeController::class, 'index']);


// ✅ PUBLIC — company self-registration (landing page signup form).
// No auth. Renamed the email-check path to avoid colliding with the
// admin-only /check-email route further down (UserAssignmentController).
Route::get('/register/check-email', [CompanyController::class, 'checkEmail']);
Route::post('/register', [CompanyController::class, 'register']);

// ✅ PUBLIC — Razorpay payment gateway, used by the landing page
// signup flow BEFORE a company/admin account exists, so these stay
// outside auth:sanctum. All three compute/verify amounts server-side
// — the frontend never dictates the final charged amount.
Route::prefix('payments')->group(function () {
    Route::post('/create-order',    [PaymentController::class, 'createOrder']);
    Route::post('/verify',          [PaymentController::class, 'verify']);
    Route::post('/validate-coupon', [PaymentController::class, 'validateCoupon']);
});

Route::prefix('energy-devices')->group(function () {
    Route::get('/', [EnergyDeviceController::class, 'index']);
    Route::post('/', [EnergyDeviceController::class, 'store']);
    Route::put('/{energyDevice}', [EnergyDeviceController::class, 'update']);
    Route::delete('/{energyDevice}', [EnergyDeviceController::class, 'destroy']);
 
    Route::get('/{uid}/readings', [EnergyDeviceController::class, 'readings']);
    Route::post('/{uid}/readings', [EnergyDeviceController::class, 'storeReading']);
    Route::post('/{uid}/readings/bulk', [EnergyDeviceController::class, 'storeReadingsBulk']);
});
 
 
 // Public — used by the signup page
Route::get('/plans', [PlanController::class, 'index']);

// Admin-only — restricted to Super Admin (user_types_id === 1) below,
// on top of auth:sanctum, since these can change live pricing.
Route::middleware(['auth:sanctum'])->group(function () {
    Route::get('/admin/plans', [PlanController::class, 'adminIndex']);
    Route::put('/admin/plans/{plan}', [PlanController::class, 'update']);
});

Route::middleware('auth:sanctum')->group(function () {

    // ✅ user + logout now handled by EmployeeDepartmentAuthController
    Route::get('/user', [EmployeeDepartmentAuthController::class, 'user'])->name('user.profile');
    Route::post('/logout', [EmployeeDepartmentAuthController::class, 'logout'])->name('logout');

    // Users
    Route::get('/users', [UserController::class, 'listUsersByAccessAndDepartmentOrDevice']);
    Route::get('/company-admins', [UserController::class, 'companyAdmins'])->name('company-admins.index');
    Route::get('/branch-admins', [UserController::class, 'branchAdmins'])->name('branch-admins.index');

    // Company
    Route::post('/companies', [CompanyController::class, 'createCompanyWithAdmin'])->name('company.detail');
    Route::get('/company', [CompanyController::class, 'index'])->name('company.index');
    Route::get('/company/{id}', [CompanyController::class, 'show'])->name('company.show');
    Route::put('/company/{id}', [CompanyController::class, 'update'])->name('company.update');
    Route::delete('/company/{id}', [CompanyController::class, 'destroy'])->name('company.destroy');

    // Branch — specific routes FIRST (before the {id} wildcard)
    Route::get('/branch/trashed', [BranchController::class, 'trashed'])->name('branch.trashed');

    // Branch — generic routes AFTER
    Route::get('/branch', [BranchController::class, 'index'])->name('branch.index');
    Route::get('/branch/{id}', [BranchController::class, 'show'])->name('branch.show');
    Route::post('/branch', [BranchController::class, 'store'])->name('branch.store');
    Route::put('/branch/{id}', [BranchController::class, 'update'])->name('branch.update');
    Route::delete('/branch/{id}', [BranchController::class, 'destroy'])->name('branch.destroy');
    Route::patch('/branch/{id}/restore', [BranchController::class, 'restore'])->name('branch.restore');

    // ManageUsers — specific routes FIRST (before {id} wildcard)
    Route::get('/manageusers/fingerprint-ids', [ManageUserController::class, 'availableFingerprintIds']);
    Route::get('/manageusers/check-scan-status', [ManageUserController::class, 'checkScanStatus']);
    Route::post('/manageusers/assign-fingerprint', [ManageUserController::class, 'assignUserToFingerprint']);
    Route::post('/manageusers/deselect-fingerprint', [ManageUserController::class, 'deselectUserForFingerprint']);
    Route::post('/manageusers/cancel-enrollment', [ManageUserController::class, 'cancelEnrollment']);

    // ManageUsers — generic routes AFTER
    Route::get('/manageusers', [ManageUserController::class, 'index']);
    Route::post('/manageusers', [ManageUserController::class, 'store'])->name('manageusers.store');
    Route::put('/manageusers/{id}', [ManageUserController::class, 'update'])->name('manageusers.update');
    Route::delete('/manageusers/{id}', [ManageUserController::class, 'destroy'])->name('manageusers.destroy');

    // Logs
    Route::get('/logs', [UserLogController::class, 'index'])->name('logs.index');
    Route::get('/logs/today', [UserLogController::class, 'todayUsers'])->name('logs.today');
    Route::get('/logs/today/active-count', [UserLogController::class, 'countTodayActiveUsers']);

    // Attendance Logs — role-based scoping (single registration; a
    // duplicate of this line used to exist further down and was removed
    // to avoid the "Route [attendance.logs] duplicate name" ambiguity)
    Route::get('/attendance-logs', [AttendanceLogsController::class, 'getLogs'])->name('attendance.logs');
    

    // Attendance
    Route::get('/attendance-status', [AttendanceReportController::class, 'attendanceStatus']);

    // ✅ NEW — Admin-only attendance edit
    Route::put('/attendance-logs/edit', [AttendanceLogsController::class, 'updateAttendance'])->name('attendance.logs.edit');

    // ✅ NEW — Employee self-service attendance (My Dashboard), strictly
    // scoped to auth()->user()->id on the backend — no user_id param.
    Route::get('/my-attendance/today',   [MyAttendanceController::class, 'today']);
    Route::get('/my-attendance/history', [MyAttendanceController::class, 'history']);
    Route::post('/my-attendance/mark',   [MyAttendanceController::class, 'mark']);

    // ✅ NEW — Employee self-service Leave/WFH requests (My Dashboard)
    Route::get('/my-leave-requests',  [MyLeaveController::class, 'index']);
    Route::post('/my-leave-requests', [MyLeaveController::class, 'store']);

    // ✅ NEW — Employee self-service profile update (My Dashboard), strictly
    // scoped to auth()->user()->id on the backend — no user_id param.
    Route::get('/my-profile', [MyProfileController::class, 'show']);
    Route::put('/my-profile', [MyProfileController::class, 'update']);

    // ✅ NEW — Employee self-service document uploads (My Dashboard), strictly
    // scoped to auth()->user()->id on the backend — no user_id param.
    Route::get('/my-documents', [MyDocumentsController::class, 'index']);
    Route::post('/my-documents', [MyDocumentsController::class, 'store']);
    Route::delete('/my-documents/{id}', [MyDocumentsController::class, 'destroy']);

    // ✅ NEW — Employee self-service Assigned Tasks (My Dashboard), strictly
    // scoped to auth()->user()->id on the backend — no user_id param.
    Route::get('/my-tasks', [MyTaskController::class, 'index']);
    Route::post('/my-tasks/{id}/complete', [MyTaskController::class, 'complete']);

    // ✅ NEW — Admin review of Leave/WFH requests (approve/reject + reason)
    Route::get('/admin/leave-requests',             [AdminLeaveController::class, 'index']);
    Route::put('/admin/leave-requests/{id}/review', [AdminLeaveController::class, 'review']);

    // ✅ NEW — Notifications (bell dropdown on admin dashboard)
    Route::get('/notifications',                [NotificationController::class, 'index']);
    Route::put('/notifications/{id}/read',      [NotificationController::class, 'markRead']);
    Route::put('/notifications/read-all',       [NotificationController::class, 'markAllRead']);

    // Devices
    Route::get('/devices/unassigned', [DeviceController::class, 'unassignedDevices']);
    Route::get('/devices/list', [DeviceController::class, 'list'])->name('list');
    Route::post('/devices/store', [DeviceController::class, 'store'])->name('store');
    Route::delete('/devices/destroy', [DeviceController::class, 'destroy'])->name('destroy');
    Route::put('/devices/update-mode', [DeviceController::class, 'updateMode']);
    Route::put('/devices/update', [DeviceController::class, 'updateDetails']);

    // Departments
    Route::get('/departments', [DepartmentController::class, 'listDepartments'])->name('listDeviceDeps');
    Route::post('/departments', [DepartmentController::class, 'createDepartmentWithAdmin']);
    Route::put('/departments/{id}', [DepartmentController::class, 'update']);

    Route::post('/attendance-logs/add', [AttendanceLogsController::class, 'addAttendance']);

    // Holidays — specific routes FIRST (before {id} wildcard)
    Route::post('/holidays/generate-sundays', [HolidayController::class, 'generateSundays']);

    // Holidays — generic routes AFTER
    Route::get('/holidays',        [HolidayController::class, 'index']);
    Route::post('/holidays',       [HolidayController::class, 'store']);
    Route::put('/holidays/{id}',   [HolidayController::class, 'update']);
    Route::delete('/holidays/{id}',[HolidayController::class, 'destroy']);
    Route::post('/holidays/bulk', [HolidayController::class, 'storeBulk']);


    Route::get('/leave-summary', [\App\Http\Controllers\Api\AdminLeaveController::class, 'summary']);
    // New route
    Route::post('/admin/leave-requests', [AdminLeaveController::class, 'store']);
    // ✅ Admin review of employee documents (approve/reject + reason)
    Route::get('/admin/documents',              [AdminDocumentsController::class, 'index']);
    Route::put('/admin/documents/{id}/review',  [AdminDocumentsController::class, 'review']);

    // ✅ NEW — Task Assignment (admin assigns a task to an employee,
    // employee gets notified, admin later reviews completed tasks)
    Route::post('/admin/tasks',               [TaskController::class, 'store']);
    Route::get('/admin/tasks',                [TaskController::class, 'index']);
    Route::put('/admin/tasks/{id}/review',    [TaskController::class, 'review']);

    // ✅ NEW — Projects (tickets always belong to one; create these
    // FIRST so a project exists to file tickets against). Specific
    // routes aren't needed here since there's no {project}/child path
    // that collides with the {ticket} wildcard below.
    Route::get('/admin/projects',            [ProjectController::class, 'index']);
    Route::post('/admin/projects',           [ProjectController::class, 'store']);
    Route::get('/admin/projects/{project}',  [ProjectController::class, 'show']);

    // ✅ NEW — Ticket Management (list/filter, create, detail, update, comments, attachments)
    Route::get('/admin/tickets',                       [TicketController::class, 'index']);
    Route::post('/admin/tickets',                       [TicketController::class, 'store']);
    Route::get('/admin/tickets/{ticket}',               [TicketController::class, 'show']);
    Route::put('/admin/tickets/{ticket}',               [TicketController::class, 'update']);
    Route::delete('/admin/tickets/{ticket}',            [TicketController::class, 'destroy']);
    Route::post('/admin/tickets/{ticket}/comments',     [TicketController::class, 'addComment']);
    Route::put('/admin/tickets/{ticket}/comments/{comment}', [TicketController::class, 'updateComment']);
    // ✅ ADDED — destroyComment() existed in TicketController but had no route
    Route::delete('/admin/tickets/{ticket}/comments/{comment}', [TicketController::class, 'destroyComment']);
    Route::post('/admin/tickets/{ticket}/attachments',  [TicketController::class, 'uploadAttachment']);
    Route::delete('/admin/tickets/{ticket}/attachments/{attachment}', [TicketController::class, 'deleteAttachment']);
    Route::get('/my-tickets', [TicketController::class, 'myTickets']);


    Route::get('/my-tickets/{id}', [MyTicketController::class, 'show']);
    Route::post('/my-tickets/{id}/comments', [MyTicketController::class, 'storeComment']);
    Route::post('/my-tickets/{id}/attachments', [MyTicketController::class, 'storeAttachment']);

    Route::get('/admin/milestones', [MilestoneController::class, 'index']);
    Route::post('/admin/milestones', [MilestoneController::class, 'store']);
    Route::put('/admin/milestones/{milestone}', [MilestoneController::class, 'update']);
    Route::delete('/admin/milestones/{milestone}', [MilestoneController::class, 'destroy']);

    Route::put('/admin/projects/{project}', [ProjectController::class, 'update']);    
    Route::delete('/admin/projects/{project}', [ProjectController::class, 'destroy']);       
    Route::patch('/admin/projects/{project}/restore', [ProjectController::class, 'restore']); 

    Route::put('/admin/leave-requests/{id}', [\App\Http\Controllers\Api\AdminLeaveController::class, 'update']);
    Route::delete('/admin/leave-requests/{id}', [\App\Http\Controllers\Api\AdminLeaveController::class, 'destroy']);
    Route::get('/admin/activity-report', [TicketController::class, 'activityReport']);

    Route::get('/check-email',                  [UserAssignmentController::class, 'checkEmailExists']);
    Route::post('/employee-assignments',         [UserAssignmentController::class, 'storeAssignment']);
    Route::get('/employee-assignments/{userId}', [UserAssignmentController::class, 'listAssignments']);
    Route::delete('/employee-assignments/{id}',  [UserAssignmentController::class, 'destroyAssignment']);
    
    Route::get('/admin/payment-orders', [AdminPaymentOrderController::class, 'index']);
    
    Route::prefix('attendance-import')->group(function () {
        Route::get('/employees',        [AttendanceImportController::class, 'employees']);
        Route::post('/excel-employees', [AttendanceImportController::class, 'excelEmployees']);
        Route::get('/mappings',         [AttendanceImportController::class, 'mappings']);
        Route::post('/mappings',        [AttendanceImportController::class, 'saveMappings']);
        Route::post('/upload',          [AttendanceImportController::class, 'upload']);
    });
});

Route::post('/v2/login', [EmployeeDepartmentAuthController::class, 'login']);
Route::post('/v2/forgot-password', [EmployeeDepartmentAuthController::class, 'forgotPassword']);
Route::post('/v2/reset-password', [EmployeeDepartmentAuthController::class, 'resetPassword']);
 
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/v2/user', [EmployeeDepartmentAuthController::class, 'user']);
    Route::post('/v2/logout', [EmployeeDepartmentAuthController::class, 'logout']);
 
    // New: multi-department support for Employees
    Route::get('/my-departments', [EmployeeDepartmentAuthController::class, 'myDepartments']);
    Route::post('/switch-department', [EmployeeDepartmentAuthController::class, 'switchDepartment']);
    Route::get('/files/{path}', [FileController::class, 'show'])->where('path', 'tickets/.*');
});