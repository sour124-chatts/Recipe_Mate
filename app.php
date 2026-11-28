<?php
declare(strict_types=1);
require __DIR__ . '/config.php';

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function role_name(string $role): string
{
    return [
        'admin' => 'Administrator',
        'project_manager' => 'Project manager',
        'team_member' => 'Team member',
    ][$role] ?? 'User';
}

function current_user(): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }
    static $user = false;
    if ($user !== false) {
        return $user;
    }
    $stmt = db()->prepare("SELECT id, name, email, role, status FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([(int) $_SESSION['user_id']]);
    $user = $stmt->fetch() ?: null;
    if (!$user || $user['status'] !== 'active') {
        unset($_SESSION['user_id'], $_SESSION['user_name'], $_SESSION['user_role']);
        return null;
    }
    $_SESSION['user_name'] = $user['name'];
    $_SESSION['user_role'] = $user['role'];
    return $user;
}

function require_login(): array
{
    $user = current_user();
    if (!$user) {
        header('Location: index.php');
        exit;
    }
    return $user;
}

function require_role(array $user, array $roles): void
{
    if (!in_array($user['role'], $roles, true)) {
        flash('error', 'You do not have permission to do that.');
        redirect('index.php');
    }
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verify_csrf(): void
{
    $sent = (string) ($_POST['csrf'] ?? '');
    if (!hash_equals(csrf_token(), $sent)) {
        http_response_code(419);
        exit('The form expired. Go back, refresh the page, and try again.');
    }
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function flash(string $kind, string $message): void
{
    $_SESSION['flash'] = ['kind' => $kind, 'message' => $message];
}

function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

function log_activity(int $userId, string $action, string $description): void
{
    $stmt = db()->prepare('INSERT INTO activity_logs (user_id, action, description) VALUES (?, ?, ?)');
    $stmt->execute([$userId, $action, mb_substr($description, 0, 500)]);
}

function notify_user(int $userId, string $title, string $message, ?string $link = null): void
{
    $stmt = db()->prepare('INSERT INTO notifications (user_id, title, message, link) VALUES (?, ?, ?, ?)');
    $stmt->execute([$userId, mb_substr($title, 0, 180), mb_substr($message, 0, 500), $link]);
}

function project_ids_for(array $user): array
{
    if ($user['role'] === 'admin') {
        return array_map('intval', db()->query('SELECT id FROM projects')->fetchAll(PDO::FETCH_COLUMN));
    }
    $stmt = db()->prepare(
        'SELECT DISTINCT p.id FROM projects p
         LEFT JOIN project_members pm ON pm.project_id = p.id
         WHERE p.manager_id = ? OR pm.user_id = ?'
    );
    $stmt->execute([(int) $user['id'], (int) $user['id']]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function can_view_project(array $user, int $projectId): bool
{
    if ($user['role'] === 'admin') {
        return true;
    }
    $stmt = db()->prepare('SELECT 1 FROM projects p LEFT JOIN project_members pm ON pm.project_id=p.id WHERE p.id=? AND (p.manager_id=? OR pm.user_id=?) LIMIT 1');
    $stmt->execute([$projectId, (int) $user['id'], (int) $user['id']]);
    return (bool) $stmt->fetchColumn();
}

function task_for_user(array $user, int $taskId): ?array
{
    $stmt = db()->prepare(
        'SELECT t.*, p.name AS project_name, p.manager_id
         FROM tasks t JOIN projects p ON p.id=t.project_id WHERE t.id=?'
    );
    $stmt->execute([$taskId]);
    $task = $stmt->fetch();
    if (!$task || !can_view_project($user, (int) $task['project_id'])) {
        return null;
    }
    if ($user['role'] === 'team_member' && (int) ($task['assigned_to'] ?? 0) !== (int) $user['id']) {
        return null;
    }
    return $task;
}

function post_string(string $key, int $max = 5000): string
{
    return mb_substr(trim((string) ($_POST[$key] ?? '')), 0, $max);
}

function valid_date_or_null(string $value): ?string
{
    if ($value === '') {
        return null;
    }
    $date = DateTime::createFromFormat('Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value ? $value : null;
}

function handle_post(array $user): void
{
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');
    $pdo = db();

    try {
        if ($action === 'logout') {
            $_SESSION = [];
            session_regenerate_id(true);
            redirect('index.php');
        }

        if ($action === 'create_project') {
            require_role($user, ['admin', 'project_manager']);
            $name = post_string('name', 180);
            $description = post_string('description', 5000);
            $start = valid_date_or_null(post_string('start_date', 10));
            $end = valid_date_or_null(post_string('end_date', 10));
            $priority = post_string('priority', 20);
            $status = post_string('status', 20);
            if ($name === '' || !in_array($priority, ['Low', 'Medium', 'High', 'Urgent'], true) || !in_array($status, ['Planned', 'Active', 'On Hold', 'Completed'], true)) {
                throw new RuntimeException('Enter a project name and choose valid project options.');
            }
            if (!empty($_POST['start_date']) && !$start || !empty($_POST['end_date']) && !$end || $start && $end && $end < $start) {
                throw new RuntimeException('Check the project dates.');
            }
            $managerId = $user['role'] === 'admin' && !empty($_POST['manager_id']) ? (int) $_POST['manager_id'] : (int) $user['id'];
            $check = $pdo->prepare("SELECT id FROM users WHERE id=? AND status='active' AND role IN ('admin','project_manager')");
            $check->execute([$managerId]);
            if (!$check->fetchColumn()) {
                throw new RuntimeException('Choose an active project manager.');
            }
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('INSERT INTO projects (name, description, manager_id, start_date, end_date, priority, status) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([$name, $description ?: null, $managerId, $start, $end, $priority, $status]);
            $projectId = (int) $pdo->lastInsertId();
            $memberIds = array_unique(array_map('intval', (array) ($_POST['members'] ?? [])));
            $memberIds[] = $managerId;
            $addMember = $pdo->prepare('INSERT IGNORE INTO project_members (project_id, user_id) SELECT ?, id FROM users WHERE id=? AND status="active" AND role="team_member"');
            foreach ($memberIds as $memberId) {
                if ($memberId !== $managerId) {
                    $addMember->execute([$projectId, $memberId]);
                    if ($addMember->rowCount()) {
                        notify_user($memberId, 'Added to a project', 'You have joined "' . $name . '".', 'index.php?view=project&id=' . $projectId);
                    }
                }
            }
            $pdo->commit();
            log_activity((int) $user['id'], 'Project created', 'Created project "' . $name . '".');
            flash('success', 'Project created.');
            redirect('index.php?view=project&id=' . $projectId);
        }

        if ($action === 'update_project') {
            require_role($user, ['admin', 'project_manager']);
            $projectId = (int) ($_POST['project_id'] ?? 0);
            if (!can_view_project($user, $projectId)) {
                throw new RuntimeException('Project not found or access denied.');
            }
            $name = post_string('name', 180);
            $description = post_string('description', 5000);
            $status = post_string('status', 20);
            $priority = post_string('priority', 20);
            $start = valid_date_or_null(post_string('start_date', 10));
            $end = valid_date_or_null(post_string('end_date', 10));
            if ($name === '' || !in_array($status, ['Planned', 'Active', 'On Hold', 'Completed'], true) || !in_array($priority, ['Low', 'Medium', 'High', 'Urgent'], true) || (!empty($_POST['start_date']) && !$start) || (!empty($_POST['end_date']) && !$end) || ($start && $end && $end < $start)) {
                throw new RuntimeException('Check the project name, dates, and options.');
            }
            $stmt = $pdo->prepare('UPDATE projects SET name=?, description=?, start_date=?, end_date=?, priority=?, status=? WHERE id=?');
            $stmt->execute([$name, $description ?: null, $start, $end, $priority, $status, $projectId]);
            log_activity((int) $user['id'], 'Project updated', 'Updated project "' . $name . '".');
            flash('success', 'Project updated.');
            redirect('index.php?view=project&id=' . $projectId);
        }

        if ($action === 'update_members') {
            require_role($user, ['admin', 'project_manager']);
            $projectId = (int) ($_POST['project_id'] ?? 0);
            $managerStmt = $pdo->prepare('SELECT manager_id, name FROM projects WHERE id=?');
            $managerStmt->execute([$projectId]);
            $project = $managerStmt->fetch();
            if (!$project || ($user['role'] !== 'admin' && (int) $project['manager_id'] !== (int) $user['id'])) {
                throw new RuntimeException('Only this project manager or an administrator can update the team.');
            }
            $newMemberIds = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['members'] ?? [])), fn($id) => $id > 0)));
            if ($newMemberIds) {
                $memberCheck = $pdo->prepare("SELECT COUNT(*) FROM users WHERE status='active' AND role='team_member' AND id IN (" . implode(',', array_fill(0, count($newMemberIds), '?')) . ')');
                $memberCheck->execute($newMemberIds);
                if ((int) $memberCheck->fetchColumn() !== count($newMemberIds)) {
                    throw new RuntimeException('Choose active team member accounts only.');
                }
            }
            $oldStmt = $pdo->prepare('SELECT user_id FROM project_members WHERE project_id=?');
            $oldStmt->execute([$projectId]);
            $oldMemberIds = array_map('intval', $oldStmt->fetchAll(PDO::FETCH_COLUMN));
            $removedIds = array_values(array_diff($oldMemberIds, $newMemberIds));
            $addedIds = array_values(array_diff($newMemberIds, $oldMemberIds));
            $pdo->beginTransaction();
            if ($removedIds) {
                $deleteMember = $pdo->prepare('DELETE FROM project_members WHERE project_id=? AND user_id=?');
                $unassign = $pdo->prepare('UPDATE tasks SET assigned_to=NULL WHERE project_id=? AND assigned_to=?');
                foreach ($removedIds as $memberId) {
                    $deleteMember->execute([$projectId, $memberId]);
                    $unassign->execute([$projectId, $memberId]);
                }
            }
            $insertMember = $pdo->prepare('INSERT IGNORE INTO project_members (project_id, user_id) VALUES (?, ?)');
            foreach ($addedIds as $memberId) {
                $insertMember->execute([$projectId, $memberId]);
                notify_user($memberId, 'Added to a project', 'You have joined "' . $project['name'] . '".', 'index.php?view=project&id=' . $projectId);
            }
            $pdo->commit();
            log_activity((int) $user['id'], 'Project team updated', 'Updated the team for "' . $project['name'] . '".');
            flash('success', 'Project team updated.');
            redirect('index.php?view=project&id=' . $projectId);
        }

        if ($action === 'create_task') {
            require_role($user, ['admin', 'project_manager']);
            $projectId = (int) ($_POST['project_id'] ?? 0);
            if (!can_view_project($user, $projectId)) {
                throw new RuntimeException('Choose a project you manage.');
            }
            $title = post_string('title', 180);
            $description = post_string('description', 5000);
            $priority = post_string('priority', 20);
            $assigned = (int) ($_POST['assigned_to'] ?? 0);
            $start = valid_date_or_null(post_string('start_date', 10));
            $due = valid_date_or_null(post_string('due_date', 10));
            if ($title === '' || !in_array($priority, ['Low', 'Medium', 'High', 'Urgent'], true) || (!empty($_POST['start_date']) && !$start) || (!empty($_POST['due_date']) && !$due) || ($start && $due && $due < $start)) {
                throw new RuntimeException('Check the task title, dates, and priority.');
            }
            if ($assigned > 0) {
                $check = $pdo->prepare('SELECT 1 FROM project_members WHERE project_id=? AND user_id=?');
                $check->execute([$projectId, $assigned]);
                $manager = $pdo->prepare('SELECT 1 FROM projects WHERE id=? AND manager_id=?');
                $manager->execute([$projectId, $assigned]);
                if (!$check->fetchColumn() && !$manager->fetchColumn()) {
                    throw new RuntimeException('Assign the task to a member of this project.');
                }
            }
            $stmt = $pdo->prepare('INSERT INTO tasks (project_id, assigned_to, created_by, title, description, priority, start_date, due_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([$projectId, $assigned ?: null, (int) $user['id'], $title, $description ?: null, $priority, $start, $due]);
            $taskId = (int) $pdo->lastInsertId();
            if ($assigned) {
                notify_user($assigned, 'New task assigned', 'You were assigned "' . $title . '".', 'index.php?view=task&id=' . $taskId);
            }
            log_activity((int) $user['id'], 'Task created', 'Created task "' . $title . '".');
            flash('success', 'Task created.');
            redirect('index.php?view=task&id=' . $taskId);
        }

        if ($action === 'update_task_status') {
            $taskId = (int) ($_POST['task_id'] ?? 0);
            $task = task_for_user($user, $taskId);
            $status = post_string('status', 30);
            if (!$task || !in_array($status, ['To Do', 'In Progress', 'Under Review', 'Completed'], true)) {
                throw new RuntimeException('Task not found or status is invalid.');
            }
            if ($user['role'] === 'team_member' && (int) $task['assigned_to'] !== (int) $user['id']) {
                throw new RuntimeException('You can update only tasks assigned to you.');
            }
            $stmt = $pdo->prepare('UPDATE tasks SET status=? WHERE id=?');
            $stmt->execute([$status, $taskId]);
            log_activity((int) $user['id'], 'Task status changed', 'Changed "' . $task['title'] . '" to ' . $status . '.');
            flash('success', 'Task status updated.');
            redirect('index.php?view=task&id=' . $taskId);
        }

        if ($action === 'add_comment') {
            $taskId = (int) ($_POST['task_id'] ?? 0);
            $task = task_for_user($user, $taskId);
            $comment = post_string('comment', 4000);
            if (!$task || $comment === '') {
                throw new RuntimeException('Write a comment on a task you can access.');
            }
            $stmt = $pdo->prepare('INSERT INTO task_comments (task_id, user_id, comment) VALUES (?, ?, ?)');
            $stmt->execute([$taskId, (int) $user['id'], $comment]);
            $recipients = array_unique(array_filter([(int) $task['assigned_to'], (int) $task['manager_id']], fn($id) => $id > 0 && $id !== (int) $user['id']));
            foreach ($recipients as $recipient) {
                notify_user($recipient, 'New task comment', $user['name'] . ' commented on "' . $task['title'] . '".', 'index.php?view=task&id=' . $taskId);
            }
            log_activity((int) $user['id'], 'Comment added', 'Commented on "' . $task['title'] . '".');
            flash('success', 'Comment added.');
            redirect('index.php?view=task&id=' . $taskId . '#comments');
        }

        if ($action === 'upload_file') {
            $taskId = (int) ($_POST['task_id'] ?? 0);
            $task = task_for_user($user, $taskId);
            $file = $_FILES['attachment'] ?? null;
            if (!$task || !$file || $file['error'] !== UPLOAD_ERR_OK) {
                throw new RuntimeException('Choose a file to upload.');
            }
            if ($file['size'] > 10 * 1024 * 1024) {
                throw new RuntimeException('Files must be 10 MB or smaller.');
            }
            $original = basename((string) $file['name']);
            $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));
            $allowed = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'png', 'jpg', 'jpeg', 'txt', 'zip'];
            if (!in_array($extension, $allowed, true)) {
                throw new RuntimeException('Allowed file types: PDF, Office documents, images, TXT, and ZIP.');
            }
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: 'application/octet-stream';
            $storageName = bin2hex(random_bytes(24)) . '.' . $extension;
            $uploadDir = __DIR__ . '/storage/uploads';
            if (!is_dir($uploadDir) && !mkdir($uploadDir, 0750, true) && !is_dir($uploadDir)) {
                throw new RuntimeException('Could not prepare the uploads folder.');
            }
            if (!move_uploaded_file($file['tmp_name'], $uploadDir . '/' . $storageName)) {
                throw new RuntimeException('The upload could not be saved.');
            }
            $stmt = $pdo->prepare('INSERT INTO task_attachments (task_id, user_id, file_name, storage_name, mime_type, file_size) VALUES (?, ?, ?, ?, ?, ?)');
            $stmt->execute([$taskId, (int) $user['id'], mb_substr($original, 0, 255), $storageName, $mime, (int) $file['size']]);
            log_activity((int) $user['id'], 'File uploaded', 'Uploaded "' . $original . '" to "' . $task['title'] . '".');
            flash('success', 'File uploaded.');
            redirect('index.php?view=task&id=' . $taskId . '#files');
        }

        if ($action === 'add_user') {
            require_role($user, ['admin']);
            $name = post_string('name', 120);
            $email = strtolower(post_string('email', 190));
            $password = (string) ($_POST['password'] ?? '');
            $role = post_string('role', 30);
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 10 || !in_array($role, ['admin', 'project_manager', 'team_member'], true)) {
                throw new RuntimeException('Enter valid user details and a password with at least 10 characters.');
            }
            $stmt = $pdo->prepare('INSERT INTO users (name, email, password_hash, role) VALUES (?, ?, ?, ?)');
            $stmt->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), $role]);
            log_activity((int) $user['id'], 'User created', 'Added ' . $name . ' as ' . role_name($role) . '.');
            flash('success', 'User added.');
            redirect('index.php?view=users');
        }

        if ($action === 'toggle_user') {
            require_role($user, ['admin']);
            $targetId = (int) ($_POST['user_id'] ?? 0);
            if ($targetId === (int) $user['id']) {
                throw new RuntimeException('You cannot deactivate your own account.');
            }
            $stmt = $pdo->prepare("UPDATE users SET status=IF(status='active','inactive','active') WHERE id=?");
            $stmt->execute([$targetId]);
            log_activity((int) $user['id'], 'User status changed', 'Changed account status for user #' . $targetId . '.');
            flash('success', 'User status updated.');
            redirect('index.php?view=users');
        }

        if ($action === 'mark_notification') {
            $stmt = $pdo->prepare('UPDATE notifications SET is_read=1 WHERE id=? AND user_id=?');
            $stmt->execute([(int) ($_POST['notification_id'] ?? 0), (int) $user['id']]);
            redirect('index.php?view=notifications');
        }

        throw new RuntimeException('That action is not available.');
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $message = $e->getCode() === '23000' ? 'That email address is already in use, or the selected record is no longer available.' : 'The change could not be saved. Check the form and try again.';
        flash('error', $message);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash('error', $e instanceof RuntimeException ? $e->getMessage() : 'Something went wrong. Please try again.');
    }
    $back = (string) ($_POST['return_to'] ?? 'index.php');
    if (!str_starts_with($back, 'index.php')) {
        $back = 'index.php';
    }
    redirect($back);
}
