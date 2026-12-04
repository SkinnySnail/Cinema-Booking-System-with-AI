<?php
require_once __DIR__ . '/../models/Permission.php';
require_once __DIR__ . '/../models/RolePermission.php';
require_once __DIR__ . '/../models/Role.php';
require_once __DIR__ . '/../models/AuditLog.php';
require_once __DIR__ . '/RoleController.php';
require_once __DIR__ . '/../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../core/Response.php';

/**
 * PermissionController
 * Admin quản lý permissions và gán cho roles
 */
class PermissionController
{
    private $permissionModel;
    private $rolePermissionModel;
    private $roleModel;
    private $auditLogModel;
    private $db;

    public function __construct()
    {
        $this->permissionModel = new Permission();
        $this->rolePermissionModel = new RolePermission();
        $this->roleModel = new Role();
        $this->auditLogModel = new AuditLog();
        $this->db = Database::getInstance()->getConnection();
    }

    /**
     * Lấy thông tin người thực hiện hiện tại (id, email/role) để ghi nhật ký kiểm toán.
     */
    private function getActorInfo(): array
    {
        $actorId = (int)($_REQUEST['auth_user_id'] ?? 0);
        $actorName = (string)($_REQUEST['auth_user_role'] ?? 'Admin');

        if ($actorId > 0) {
            $stmt = $this->db->prepare("SELECT email FROM users WHERE id = :id");
            $stmt->execute([':id' => $actorId]);
            $email = $stmt->fetchColumn();
            if ($email) {
                $actorName = $email;
            }
        }

        return [$actorId, $actorName];
    }

    /**
     * Lọc danh sách permission_ids theo thẩm quyền của base_role (khớp RoleController::getScopeRestrictions).
     */
    private function filterPermsByBaseRole(array $permIds, string $baseRole): array
    {
        if ($baseRole === 'admin' || empty($permIds)) {
            return array_values(array_unique(array_map('intval', $permIds)));
        }

        $restrictions = RoleController::getScopeRestrictions($baseRole);
        $disallowedModules = $restrictions['disallowed_modules'] ?? [];
        $disallowedPrefixes = $restrictions['disallowed_prefixes'] ?? [];

        $allPerms = $this->permissionModel->getAll();
        $permMap = [];
        foreach ($allPerms as $p) {
            $permMap[(int)$p['id']] = $p;
        }

        $filtered = [];
        foreach (array_unique(array_map('intval', $permIds)) as $pid) {
            if (!isset($permMap[$pid])) {
                continue;
            }
            $p = $permMap[$pid];

            if (in_array($p['module'], $disallowedModules, true)) {
                continue;
            }

            $isDisallowed = false;
            foreach ($disallowedPrefixes as $prefix) {
                if (strpos((string)$p['name'], (string)$prefix) === 0) {
                    $isDisallowed = true;
                    break;
                }
            }

            if (!$isDisallowed) {
                $filtered[] = $pid;
            }
        }

        return $filtered;
    }

    // ============================================
    // PERMISSIONS MANAGEMENT
    // ============================================

    /**
     * GET /api/permissions
     * Lấy danh sách tất cả permissions
     * Authorization: Admin only
     */
    public function index()
    {
        try {
            AuthMiddleware::requireAdmin();

            $filters = [
                'module' => $_GET['module'] ?? null,
                'search' => $_GET['search'] ?? null
            ];

            $permissions = $this->permissionModel->getAll($filters);

            // Group by module
            $grouped = [];
            foreach ($permissions as $permission) {
                $module = $permission['module'];
                if (!isset($grouped[$module])) {
                    $grouped[$module] = [];
                }
                $grouped[$module][] = $permission;
            }

            return Response::success([
                'permissions' => $permissions,
                'grouped' => $grouped,
                'modules' => $this->permissionModel->getAllModules()
            ]);

        } catch (Exception $e) {
            return Response::error('Lỗi hệ thống: ' . $e->getMessage(), 500);
        }
    }

    /**
     * POST /api/permissions
     * Tạo permission mới
     * Authorization: Admin only
     */
    public function create()
    {
        try {
            AuthMiddleware::requireAdmin();

            $data = json_decode(file_get_contents('php://input'), true);

            // Validate required fields
            $required = ['name', 'display_name', 'module'];
            foreach ($required as $field) {
                if (empty($data[$field])) {
                    return Response::error("Thiếu thông tin: $field", 400);
                }
            }

            // Validate permission name format (module.action)
            if (!preg_match('/^[a-z_]+\.[a-z_]+$/', $data['name'])) {
                return Response::error('Tên permission phải theo format: module.action (vd: movies.create)', 400);
            }

            // Check duplicate
            if ($this->permissionModel->exists($data['name'])) {
                return Response::error('Permission name đã tồn tại', 409);
            }

            $permissionId = $this->permissionModel->create([
                'name' => $data['name'],
                'display_name' => $data['display_name'],
                'description' => $data['description'] ?? '',
                'module' => $data['module']
            ]);

            if (!$permissionId) {
                return Response::error('Tạo permission thất bại', 500);
            }

            $permission = $this->permissionModel->getById($permissionId);

            return Response::success([
                'message' => 'Tạo permission thành công',
                'permission' => $permission
            ], 201);

        } catch (Exception $e) {
            return Response::error('Lỗi hệ thống: ' . $e->getMessage(), 500);
        }
    }

    /**
     * PUT /api/permissions/:id
     * Cập nhật permission
     * Authorization: Admin only
     */
    public function update($id)
    {
        try {
            AuthMiddleware::requireAdmin();

            $permission = $this->permissionModel->getById($id);
            if (!$permission) {
                return Response::error('Không tìm thấy permission', 404);
            }

            $data = json_decode(file_get_contents('php://input'), true);

            $updated = $this->permissionModel->update($id, [
                'display_name' => $data['display_name'] ?? $permission['display_name'],
                'description' => $data['description'] ?? $permission['description'],
                'module' => $data['module'] ?? $permission['module']
            ]);

            if (!$updated) {
                return Response::error('Cập nhật thất bại', 500);
            }

            $permission = $this->permissionModel->getById($id);

            return Response::success([
                'message' => 'Cập nhật permission thành công',
                'permission' => $permission
            ]);

        } catch (Exception $e) {
            return Response::error('Lỗi hệ thống: ' . $e->getMessage(), 500);
        }
    }

    /**
     * DELETE /api/permissions/:id
     * Xóa permission
     * Authorization: Admin only
     */
    public function delete($id)
    {
        try {
            AuthMiddleware::requireAdmin();

            $permission = $this->permissionModel->getById($id);
            if (!$permission) {
                return Response::error('Không tìm thấy permission', 404);
            }

            // Check if permission is assigned to any roles
            $roles = $this->rolePermissionModel->getRolesByPermission($id);
            if (!empty($roles)) {
                $roleNames = array_column($roles, 'name');
                return Response::error(
                    'Không thể xóa permission đang được sử dụng bởi roles: ' . implode(', ', $roleNames), 
                    409
                );
            }

            $deleted = $this->permissionModel->delete($id);

            if (!$deleted) {
                return Response::error('Xóa thất bại', 500);
            }

            return Response::success([
                'message' => 'Xóa permission thành công'
            ]);

        } catch (Exception $e) {
            return Response::error('Lỗi hệ thống: ' . $e->getMessage(), 500);
        }
    }

    // ============================================
    // TOGGLE ACTIVE (KHÓA/MỞ KHÓA)
    // ============================================

    /**
     * PUT /api/permissions/:id/toggle-active
     * Khóa/mở khóa permission
     * Authorization: Admin only
     */
    public function toggleActive($id)
    {
        try {
            AuthMiddleware::requireAdmin();

            $permission = $this->permissionModel->getById($id);
            if (!$permission) {
                return Response::error('Không tìm thấy permission', 404);
            }

            $updated = $this->permissionModel->toggleActive($id);

            if (!$updated) {
                return Response::error('Không thể cập nhật trạng thái', 500);
            }

            $status = $updated['is_active'] ? 'mở khóa' : 'khóa';
            return Response::success([
                'permission' => $updated,
                'message' => "Đã {$status} permission: {$updated['display_name']}"
            ]);

        } catch (Exception $e) {
            return Response::error('Lỗi hệ thống: ' . $e->getMessage(), 500);
        }
    }

    // ============================================
    // ROLE PERMISSIONS MANAGEMENT
    // ============================================

    /**
     * GET /api/roles/:roleId/permissions
     * Lấy tất cả permissions của một role
     * Authorization: Admin only
     */
    public function getRolePermissions($roleId)
    {
        try {
            AuthMiddleware::requireAdmin();

            $role = $this->roleModel->getById($roleId);
            if (!$role) {
                return Response::error('Không tìm thấy role', 404);
            }

            $permissions = $this->rolePermissionModel->getPermissionsByRole($roleId);
            $grouped = $this->rolePermissionModel->getPermissionsByRoleGrouped($roleId);

            return Response::success([
                'role' => $role,
                'permissions' => $permissions,
                'grouped' => $grouped,
                'total' => count($permissions)
            ]);

        } catch (Exception $e) {
            return Response::error('Lỗi hệ thống: ' . $e->getMessage(), 500);
        }
    }

    /**
     * POST /api/roles/:roleId/permissions
     * Gán permission cho role
     * Authorization: Admin only
     */
    public function assignPermission($roleId)
    {
        try {
            AuthMiddleware::requireAdmin();

            $role = $this->roleModel->getById($roleId);
            if (!$role) {
                return Response::error('Không tìm thấy role', 404);
            }

            if ((int)($role['is_system'] ?? 0) === 1) {
                return Response::error('Vai trò hệ thống mặc định là chỉ đọc và không thể chỉnh sửa quyền hạn.', 400);
            }

            $data = json_decode(file_get_contents('php://input'), true) ?: [];

            if (empty($data['permission_id'])) {
                return Response::error('Thiếu permission_id', 400);
            }

            $permissionId = (int)$data['permission_id'];
            $permission = $this->permissionModel->getById($permissionId);
            if (!$permission) {
                return Response::error('Không tìm thấy permission', 404);
            }

            $baseRole = (string)($role['base_role'] ?? 'staff');
            if (empty($this->filterPermsByBaseRole([$permissionId], $baseRole))) {
                return Response::error('Quyền này vượt thẩm quyền của nhóm vai trò hiện tại.', 400);
            }

            $oldPermissions = $this->rolePermissionModel->getPermissionsByRole($roleId);
            $oldPermNames = array_values(array_column($oldPermissions, 'name'));

            $assigned = $this->rolePermissionModel->assignPermission($roleId, $permissionId);

            if (!$assigned) {
                return Response::error('Gán permission thất bại', 500);
            }

            $newPermissions = $this->rolePermissionModel->getPermissionsByRole($roleId);
            $newPermNames = array_values(array_column($newPermissions, 'name'));
            $reason = trim((string)($data['reason'] ?? ''));
            if ($reason === '') {
                $reason = "Gán quyền '{$permission['name']}' cho vai trò '{$role['name']}'";
            }

            list($actorId, $actorName) = $this->getActorInfo();
            $this->auditLogModel->log(
                $actorId,
                $actorName,
                'ROLE_PERMISSIONS_SYNC',
                'ROLE',
                (int)$roleId,
                $role['display_name'] ?: $role['name'],
                $reason,
                ['permissions' => $oldPermNames, 'count' => count($oldPermNames)],
                ['permissions' => $newPermNames, 'count' => count($newPermNames)]
            );

            return Response::success([
                'message' => "Đã gán permission '{$permission['display_name']}' cho role '{$role['name']}'",
                'role' => $role,
                'permission' => $permission
            ]);

        } catch (Exception $e) {
            return Response::error('Lỗi hệ thống: ' . $e->getMessage(), 500);
        }
    }

    /**
     * DELETE /api/roles/:roleId/permissions/:permissionId
     * Thu hồi permission từ role
     * Authorization: Admin only
     */
    public function revokePermission($roleId, $permissionId)
    {
        try {
            AuthMiddleware::requireAdmin();

            $role = $this->roleModel->getById($roleId);
            if (!$role) {
                return Response::error('Không tìm thấy role', 404);
            }

            if ((int)($role['is_system'] ?? 0) === 1) {
                return Response::error('Vai trò hệ thống mặc định là chỉ đọc và không thể chỉnh sửa quyền hạn.', 400);
            }

            $permission = $this->permissionModel->getById($permissionId);
            if (!$permission) {
                return Response::error('Không tìm thấy permission', 404);
            }

            $oldPermissions = $this->rolePermissionModel->getPermissionsByRole($roleId);
            $oldPermNames = array_values(array_column($oldPermissions, 'name'));

            $revoked = $this->rolePermissionModel->revokePermission($roleId, $permissionId);

            if (!$revoked) {
                return Response::error('Thu hồi permission thất bại', 500);
            }

            $newPermissions = $this->rolePermissionModel->getPermissionsByRole($roleId);
            $newPermNames = array_values(array_column($newPermissions, 'name'));
            $reason = trim((string)($_GET['reason'] ?? ''));
            if ($reason === '') {
                $reason = "Thu hồi quyền '{$permission['name']}' từ vai trò '{$role['name']}'";
            }

            list($actorId, $actorName) = $this->getActorInfo();
            $this->auditLogModel->log(
                $actorId,
                $actorName,
                'ROLE_PERMISSIONS_SYNC',
                'ROLE',
                (int)$roleId,
                $role['display_name'] ?: $role['name'],
                $reason,
                ['permissions' => $oldPermNames, 'count' => count($oldPermNames)],
                ['permissions' => $newPermNames, 'count' => count($newPermNames)]
            );

            return Response::success([
                'message' => "Đã thu hồi permission '{$permission['display_name']}' từ role '{$role['name']}'"
            ]);

        } catch (Exception $e) {
            return Response::error('Lỗi hệ thống: ' . $e->getMessage(), 500);
        }
    }

    /**
     * PUT /api/roles/:roleId/permissions/sync
     * Đồng bộ toàn bộ permissions cho role
     * Authorization: Admin only
     */
    public function syncPermissions($roleId)
    {
        try {
            AuthMiddleware::requireAdmin();

            $role = $this->roleModel->getById($roleId);
            if (!$role) {
                return Response::error('Không tìm thấy role', 404);
            }

            if ((int)($role['is_system'] ?? 0) === 1) {
                return Response::error('Vai trò hệ thống mặc định là chỉ đọc và không thể chỉnh sửa quyền hạn.', 400);
            }

            $data = json_decode(file_get_contents('php://input'), true) ?: [];

            if (!isset($data['permission_ids']) || !is_array($data['permission_ids'])) {
                return Response::error('Thiếu hoặc sai định dạng permission_ids (phải là array)', 400);
            }

            $reason = trim((string)($data['reason'] ?? ''));
            if ($reason === '') {
                return Response::error('Vui lòng nhập lý do thay đổi quyền hạn để lưu vào nhật ký kiểm toán.', 400);
            }

            // Validate all permission IDs exist
            $requestedPermIds = array_map('intval', $data['permission_ids']);
            foreach ($requestedPermIds as $permissionId) {
                if (!$this->permissionModel->getById($permissionId)) {
                    return Response::error("Permission ID $permissionId không tồn tại", 404);
                }
            }

            // Lọc bỏ các quyền nhạy cảm vượt thẩm quyền của base_role
            $baseRole = (string)($role['base_role'] ?? 'staff');
            $filteredPermIds = $this->filterPermsByBaseRole($requestedPermIds, $baseRole);

            $oldPermissions = $this->rolePermissionModel->getPermissionsByRole($roleId);
            $oldPermNames = array_values(array_column($oldPermissions, 'name'));

            $synced = $this->rolePermissionModel->syncPermissions($roleId, $filteredPermIds);

            if (!$synced) {
                return Response::error('Đồng bộ permissions thất bại', 500);
            }

            $permissions = $this->rolePermissionModel->getPermissionsByRole($roleId);
            $newPermNames = array_values(array_column($permissions, 'name'));

            // Ghi nhật ký kiểm toán (Append-only Audit Log)
            list($actorId, $actorName) = $this->getActorInfo();
            $this->auditLogModel->log(
                $actorId,
                $actorName,
                'ROLE_PERMISSIONS_SYNC',
                'ROLE',
                (int)$roleId,
                $role['display_name'] ?: $role['name'],
                $reason,
                ['permissions' => $oldPermNames, 'count' => count($oldPermNames)],
                ['permissions' => $newPermNames, 'count' => count($newPermNames)]
            );

            return Response::success([
                'message' => 'Đồng bộ permissions thành công',
                'role' => $role,
                'permissions' => $permissions,
                'total' => count($permissions)
            ]);

        } catch (Exception $e) {
            return Response::error('Lỗi hệ thống: ' . $e->getMessage(), 500);
        }
    }
}
