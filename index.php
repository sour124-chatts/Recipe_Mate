<?php
declare(strict_types=1);
require __DIR__ . '/app.php';

$dbReady = true;
$dbMessage = '';
$user = null;
try {
    $pdo = db();
    $user = current_user();
} catch (Throwable $exception) {
    $dbReady = false;
    $dbMessage = $exception->getMessage();
}

if ($dbReady && !$user && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (($_POST['action'] ?? '') === 'login') {
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        $stmt = db()->prepare('SELECT id, name, email, password_hash, role, status FROM users WHERE email=? LIMIT 1');
        $stmt->execute([$email]);
        $candidate = $stmt->fetch();
        if ($candidate && $candidate['status'] === 'active' && password_verify($password, $candidate['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int) $candidate['id'];
            $_SESSION['user_name'] = $candidate['name'];
            $_SESSION['user_role'] = $candidate['role'];
            log_activity((int) $candidate['id'], 'Signed in', 'Signed in to the system.');
            redirect('index.php');
        }
        flash('error', 'The email or password is incorrect, or this account is inactive.');
    }
}

if ($dbReady && $user && $_SERVER['REQUEST_METHOD'] === 'POST') {
    handle_post($user);
}

if ($dbReady && isset($_GET['download'])) {
    $downloadUser = require_login();
    $stmt = db()->prepare('SELECT a.*, t.project_id FROM task_attachments a JOIN tasks t ON t.id=a.task_id WHERE a.id=?');
    $stmt->execute([(int) $_GET['download']]);
    $file = $stmt->fetch();
    if (!$file || !can_view_project($downloadUser, (int) $file['project_id']) || ($downloadUser['role'] === 'team_member' && !task_for_user($downloadUser, (int) $file['task_id']))) {
        http_response_code(404);
        exit('File not found.');
    }
    $path = __DIR__ . '/storage/uploads/' . basename($file['storage_name']);
    if (!is_file($path)) {
        http_response_code(404);
        exit('File not found.');
    }
    header('Content-Type: ' . $file['mime_type']);
    header('Content-Length: ' . filesize($path));
    $downloadName = str_replace(["\r", "\n", '"'], '', basename($file['file_name']));
    header('Content-Disposition: attachment; filename="' . $downloadName . '"');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}

if (!$dbReady):
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Database setup · ProjectFlow</title><link rel="stylesheet" href="assets/style.css"></head>
<body class="auth-page"><main class="auth-card"><a class="brand brand-large" href="index.php"><span class="brand-mark">P</span> ProjectFlow</a><p class="eyebrow">DATABASE CONNECTION</p><h1>Connect your MySQL database</h1><p class="muted">Create a database named <strong>project_management</strong> in phpMyAdmin, import <code>database.sql</code>, then check the connection values in <code>config.php</code>.</p><div class="alert alert-error"><?= e($dbMessage) ?></div><p class="small muted">For XAMPP, start Apache and MySQL from the Control Panel, then open phpMyAdmin at <code>http://localhost/phpmyadmin</code>.</p></main></body></html>
<?php
exit;
endif;

if (!$user):
$hasUsers = (int) db()->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0;
$notice = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Sign in · ProjectFlow</title><link rel="stylesheet" href="assets/style.css"></head>
<body class="auth-page">
<main class="auth-card">
    <a class="brand brand-large" href="index.php"><span class="brand-mark">P</span> ProjectFlow</a>
    <p class="eyebrow">PROJECT MANAGEMENT</p><h1>Welcome back</h1>
    <p class="muted">Sign in to see your projects and tasks.</p>
    <?php if ($notice): ?><div class="alert alert-<?= e($notice['kind']) ?>"><?= e($notice['message']) ?></div><?php endif; ?>
    <form method="post" class="stack">
        <?= csrf_field() ?><input type="hidden" name="action" value="login">
        <label>Email address<input type="email" name="email" autocomplete="username" required autofocus></label>
        <label>Password<input type="password" name="password" autocomplete="current-password" required></label>
        <button class="button button-primary button-full" type="submit">Sign in <span aria-hidden="true">→</span></button>
    </form>
    <?php if (!$hasUsers): ?><p class="small muted">First time here? <a href="setup.php">Create the administrator account</a>.</p><?php endif; ?>
</main>
</body></html>
<?php
exit;
endif;

$view = (string) ($_GET['view'] ?? 'dashboard');
$allowedViews = ['dashboard', 'projects', 'project', 'tasks', 'task', 'users', 'reports', 'activity', 'notifications'];
if (!in_array($view, $allowedViews, true)) {
    $view = 'dashboard';
}
$role = $user['role'];
$userId = (int) $user['id'];
$notice = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$stmt = db()->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0');
$stmt->execute([$userId]);
$unreadCount = (int) $stmt->fetchColumn();
$projectIds = project_ids_for($user);
$inClause = $projectIds ? implode(',', array_fill(0, count($projectIds), '?')) : 'NULL';

$projects = [];
$tasks = [];
$members = [];
$dataError = '';
try {
    if ($view === 'dashboard' || $view === 'projects' || $view === 'reports' || $view === 'project') {
        $sql = "SELECT p.*, u.name AS manager_name,
                    (SELECT COUNT(*) FROM tasks t WHERE t.project_id=p.id) AS task_count,
                    (SELECT COUNT(*) FROM tasks t WHERE t.project_id=p.id AND t.status='Completed') AS completed_count
                FROM projects p JOIN users u ON u.id=p.manager_id";
        if ($role !== 'admin') {
            $sql .= " WHERE p.id IN ($inClause)";
            $stmt = db()->prepare($sql . ' ORDER BY p.updated_at DESC');
            $stmt->execute($projectIds);
        } else {
            $stmt = db()->query($sql . ' ORDER BY p.updated_at DESC');
        }
        $projects = $stmt->fetchAll();
    }
    if (in_array($view, ['dashboard', 'tasks', 'project', 'task', 'reports'], true)) {
        $sql = "SELECT t.*, p.name AS project_name, u.name AS assignee_name
                FROM tasks t JOIN projects p ON p.id=t.project_id
                LEFT JOIN users u ON u.id=t.assigned_to";
        $params = [];
        $filters = [];
        if ($role !== 'admin') {
            $filters[] = "t.project_id IN ($inClause)";
            $params = array_merge($params, $projectIds);
        }
        if ($role === 'team_member') {
            $filters[] = 't.assigned_to=?';
            $params[] = $userId;
        }
        if ($filters) {
            $sql .= ' WHERE ' . implode(' AND ', $filters);
        }
        $stmt = db()->prepare($sql . ' ORDER BY (t.due_date IS NULL), t.due_date ASC, t.updated_at DESC');
        $stmt->execute($params);
        $tasks = $stmt->fetchAll();
    }
    if (in_array($view, ['project', 'projects'], true) && in_array($role, ['admin', 'project_manager'], true)) {
        $members = db()->query("SELECT id, name, role FROM users WHERE status='active' AND role='team_member' ORDER BY name")->fetchAll();
    }
} catch (Throwable $exception) {
    $dataError = $exception->getMessage();
}

$selectedProject = null;
$selectedTask = null;
$projectTeam = [];
$taskComments = [];
$taskFiles = [];
if ($view === 'project' && !$dataError) {
    $selectedId = (int) ($_GET['id'] ?? 0);
    foreach ($projects as $row) {
        if ((int) $row['id'] === $selectedId) {
            $selectedProject = $row;
            break;
        }
    }
    if ($selectedProject) {
        $stmt = db()->prepare('SELECT u.id, u.name, u.email, u.role FROM project_members pm JOIN users u ON u.id=pm.user_id WHERE pm.project_id=? AND u.status="active" ORDER BY u.name');
        $stmt->execute([$selectedId]);
        $projectTeam = $stmt->fetchAll();
    }
}
if ($view === 'task' && !$dataError) {
    $selectedTask = task_for_user($user, (int) ($_GET['id'] ?? 0));
    if (!$selectedTask) {
        http_response_code(404);
    } else {
        $stmt = db()->prepare('SELECT c.*, u.name AS user_name FROM task_comments c JOIN users u ON u.id=c.user_id WHERE c.task_id=? ORDER BY c.created_at DESC');
        $stmt->execute([(int) $selectedTask['id']]);
        $taskComments = $stmt->fetchAll();
        $stmt = db()->prepare('SELECT a.*, u.name AS uploader_name FROM task_attachments a JOIN users u ON u.id=a.user_id WHERE a.task_id=? ORDER BY a.uploaded_at DESC');
        $stmt->execute([(int) $selectedTask['id']]);
        $taskFiles = $stmt->fetchAll();
    }
}

if (isset($_GET['export']) && $_GET['export'] === 'tasks') {
    if (!in_array($role, ['admin', 'project_manager'], true)) {
        http_response_code(403);
        exit('Forbidden.');
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="project-tasks.csv"');
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Task', 'Project', 'Assignee', 'Priority', 'Status', 'Due date']);
    foreach ($tasks as $task) {
        fputcsv($output, [$task['title'], $task['project_name'], $task['assignee_name'] ?? 'Unassigned', $task['priority'], $task['status'], $task['due_date'] ?? '']);
    }
    fclose($output);
    exit;
}

function task_status_class(string $status): string
{
    return match ($status) {
        'Completed' => 'status-completed',
        'In Progress' => 'status-progress',
        'Under Review' => 'status-review',
        'On Hold' => 'status-hold',
        default => 'status-todo',
    };
}
function priority_class(string $priority): string
{
    return 'priority-' . strtolower($priority);
}
function progress_percent(array $project): int
{
    return (int) $project['task_count'] > 0 ? (int) round(((int) $project['completed_count'] / (int) $project['task_count']) * 100) : 0;
}
function is_overdue(array $task): bool
{
    return !empty($task['due_date']) && $task['status'] !== 'Completed' && $task['due_date'] < date('Y-m-d');
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e(ucfirst($view === 'dashboard' ? 'Overview' : $view)) ?> · ProjectFlow</title>
    <link rel="stylesheet" href="assets/style.css">
</head>
<body>
<div class="app-shell">
    <aside class="sidebar">
        <a class="brand" href="index.php"><span class="brand-mark">P</span><span>ProjectFlow</span></a>
        <div class="workspace-label">WORKSPACE</div>
        <nav class="nav-list" aria-label="Main navigation">
            <a class="nav-link <?= $view === 'dashboard' ? 'active' : '' ?>" href="index.php"><span class="nav-icon">▦</span> Overview</a>
            <a class="nav-link <?= in_array($view, ['projects', 'project'], true) ? 'active' : '' ?>" href="index.php?view=projects"><span class="nav-icon">▣</span> Projects</a>
            <a class="nav-link <?= in_array($view, ['tasks', 'task'], true) ? 'active' : '' ?>" href="index.php?view=tasks"><span class="nav-icon">☷</span> Tasks</a>
            <a class="nav-link <?= $view === 'notifications' ? 'active' : '' ?>" href="index.php?view=notifications"><span class="nav-icon">♧</span> Notifications <?php if ($unreadCount): ?><span class="nav-count"><?= $unreadCount ?></span><?php endif; ?></a>
            <?php if (in_array($role, ['admin', 'project_manager'], true)): ?><a class="nav-link <?= $view === 'reports' ? 'active' : '' ?>" href="index.php?view=reports"><span class="nav-icon">▤</span> Reports</a><?php endif; ?>
            <?php if ($role === 'admin'): ?><div class="workspace-label nav-gap">ADMINISTRATION</div><a class="nav-link <?= $view === 'users' ? 'active' : '' ?>" href="index.php?view=users"><span class="nav-icon">♙</span> Users</a><a class="nav-link <?= $view === 'activity' ? 'active' : '' ?>" href="index.php?view=activity"><span class="nav-icon">◷</span> Activity log</a><?php endif; ?>
        </nav>
        <div class="sidebar-bottom">
            <div class="profile-mini"><span class="avatar"><?= e(strtoupper(substr($user['name'], 0, 1))) ?></span><span><strong><?= e($user['name']) ?></strong><small><?= e(role_name($role)) ?></small></span></div>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="logout"><button class="logout-button" type="submit">↗ Sign out</button></form>
        </div>
    </aside>
    <main class="main-area">
        <header class="topbar">
            <div><p class="breadcrumb">Workspace <span>/</span> <?= e(ucfirst($view === 'dashboard' ? 'Overview' : $view)) ?></p><h1><?= e(match ($view) { 'dashboard' => 'Good to see you, ' . $user['name'], 'projects' => 'Projects', 'project' => $selectedProject['name'] ?? 'Project details', 'tasks' => 'Tasks', 'task' => $selectedTask['title'] ?? 'Task details', 'users' => 'User management', 'reports' => 'Reports', 'activity' => 'Activity log', 'notifications' => 'Notifications', default => 'Overview' }) ?></h1></div>
            <a class="notification-button" href="index.php?view=notifications" aria-label="Notifications">♧<?php if ($unreadCount): ?><span></span><?php endif; ?></a>
        </header>
        <div class="page-content">
            <?php if ($notice): ?><div class="alert alert-<?= e($notice['kind']) ?>"><?= e($notice['message']) ?></div><?php endif; ?>
            <?php if ($dataError): ?><div class="alert alert-error">Could not load this page. Check the database tables and refresh.</div><?php endif; ?>

            <?php if ($view === 'dashboard'):
                $visibleTasks = $tasks;
                $totalTasks = count($visibleTasks);
                $doneTasks = count(array_filter($visibleTasks, fn($t) => $t['status'] === 'Completed'));
                $openTasks = $totalTasks - $doneTasks;
                $overdueTasks = count(array_filter($visibleTasks, 'is_overdue'));
                $activeProjects = count(array_filter($projects, fn($p) => $p['status'] === 'Active'));
                $recentTasks = array_slice($visibleTasks, 0, 6);
            ?>
                <section class="welcome-banner"><div><p class="eyebrow">YOUR WORKSPACE AT A GLANCE</p><h2>Make progress visible.</h2><p>Stay on top of projects, deadlines, and what your team is moving forward.</p></div><div class="banner-art"><span class="art-circle"></span><span class="art-card">✓ &nbsp; Work in motion</span><span class="art-line"></span></div></section>
                <section class="stats-grid">
                    <article class="stat-card"><div class="stat-top"><span class="stat-icon violet">▣</span><span class="stat-caption">Across your workspace</span></div><strong><?= count($projects) ?></strong><span class="stat-label">Projects</span><div class="stat-foot"><?= $activeProjects ?> active right now</div></article>
                    <article class="stat-card"><div class="stat-top"><span class="stat-icon blue">☷</span><span class="stat-caption">Assigned work</span></div><strong><?= $totalTasks ?></strong><span class="stat-label">Total tasks</span><div class="stat-foot"><?= $openTasks ?> still in progress</div></article>
                    <article class="stat-card"><div class="stat-top"><span class="stat-icon green">✓</span><span class="stat-caption">Nice work</span></div><strong><?= $doneTasks ?></strong><span class="stat-label">Tasks completed</span><div class="stat-foot"><?= $totalTasks ? (int) round($doneTasks / $totalTasks * 100) : 0 ?>% completion rate</div></article>
                    <article class="stat-card"><div class="stat-top"><span class="stat-icon orange">◷</span><span class="stat-caption">Needs attention</span></div><strong><?= $overdueTasks ?></strong><span class="stat-label">Overdue tasks</span><div class="stat-foot">Based on open task deadlines</div></article>
                </section>
                <div class="content-grid">
                    <section class="panel panel-wide"><div class="panel-heading"><div><p class="eyebrow">OVERVIEW</p><h2>Projects in motion</h2></div><a class="text-link" href="index.php?view=projects">All projects <span>→</span></a></div>
                        <?php if (!$projects): ?><div class="empty-state"><div class="empty-icon">▣</div><h3>Your projects will show up here</h3><p>Create a project to give your team a shared place to work.</p><?php if (in_array($role, ['admin', 'project_manager'], true)): ?><a class="button button-primary" href="index.php?view=projects">Create your first project</a><?php endif; ?></div>
                        <?php else: ?><div class="project-list"><?php foreach (array_slice($projects, 0, 4) as $project): $progress = progress_percent($project); ?><a class="project-row" href="index.php?view=project&id=<?= (int) $project['id'] ?>"><span class="project-color color-<?= (int) $project['id'] % 5 ?>"></span><span class="project-main"><strong><?= e($project['name']) ?></strong><small><?= e($project['manager_name']) ?> · <?= (int) $project['task_count'] ?> tasks</small></span><span class="progress-wrap"><span class="progress-track"><span style="width:<?= $progress ?>%"></span></span><small><?= $progress ?>%</small></span><span class="status-pill <?= task_status_class($project['status']) ?>"><?= e($project['status']) ?></span></a><?php endforeach; ?></div><?php endif; ?>
                    </section>
                    <section class="panel"><div class="panel-heading"><div><p class="eyebrow">UP NEXT</p><h2>Upcoming tasks</h2></div><a class="icon-link" href="index.php?view=tasks" aria-label="View all tasks">→</a></div>
                        <?php $upcoming = array_slice(array_values(array_filter($tasks, fn($t) => $t['status'] !== 'Completed')), 0, 5); if (!$upcoming): ?><p class="muted pad-top">No open tasks at the moment.</p><?php else: ?><div class="task-preview-list"><?php foreach ($upcoming as $task): ?><a class="task-preview" href="index.php?view=task&id=<?= (int) $task['id'] ?>"><span class="task-check <?= $task['status'] === 'Completed' ? 'checked' : '' ?>"></span><span class="task-preview-main"><strong><?= e($task['title']) ?></strong><small><?= e($task['project_name']) ?></small></span><span class="task-date <?= is_overdue($task) ? 'date-overdue' : '' ?>"><?= $task['due_date'] ? e(date('M j', strtotime($task['due_date']))) : 'No date' ?></span></a><?php endforeach; ?></div><?php endif; ?>
                    </section>
                </div>
                <section class="panel"><div class="panel-heading"><div><p class="eyebrow">LATEST UPDATES</p><h2>Tasks to keep an eye on</h2></div><a class="text-link" href="index.php?view=tasks">See all tasks <span>→</span></a></div><?php if (!$recentTasks): ?><p class="muted">Tasks will appear here as your projects get moving.</p><?php else: ?><div class="table-wrap"><table><thead><tr><th>Task</th><th>Project</th><th>Assignee</th><th>Due date</th><th>Priority</th><th>Status</th></tr></thead><tbody><?php foreach ($recentTasks as $task): ?><tr><td><a class="table-primary" href="index.php?view=task&id=<?= (int) $task['id'] ?>"><?= e($task['title']) ?></a></td><td><?= e($task['project_name']) ?></td><td><?= e($task['assignee_name'] ?? 'Unassigned') ?></td><td class="<?= is_overdue($task) ? 'date-overdue' : '' ?>"><?= $task['due_date'] ? e(date('M j, Y', strtotime($task['due_date']))) : '—' ?></td><td><span class="priority <?= priority_class($task['priority']) ?>"><?= e($task['priority']) ?></span></td><td><span class="status-pill <?= task_status_class($task['status']) ?>"><?= e($task['status']) ?></span></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>

            <?php elseif ($view === 'projects'): ?>
                <div class="page-intro"><div><p class="muted">A shared view of the work your team is planning and delivering.</p></div><?php if (in_array($role, ['admin', 'project_manager'], true)): ?><a class="button button-primary" href="#new-project">＋ New project</a><?php endif; ?></div>
                <section class="panel">
                    <?php if (!$projects): ?><div class="empty-state"><div class="empty-icon">▣</div><h3>No projects yet</h3><p>Start by creating the first project in your workspace.</p></div><?php else: ?><div class="project-grid"><?php foreach ($projects as $project): $progress = progress_percent($project); ?><a class="project-card" href="index.php?view=project&id=<?= (int) $project['id'] ?>"><div class="project-card-top"><span class="project-color color-<?= (int) $project['id'] % 5 ?>"></span><span class="status-pill <?= task_status_class($project['status']) ?>"><?= e($project['status']) ?></span></div><h3><?= e($project['name']) ?></h3><p><?= e($project['description'] ?: 'No description added yet.') ?></p><div class="project-card-meta"><span>Lead</span><strong><?= e($project['manager_name']) ?></strong></div><div class="project-card-meta"><span>Deadline</span><strong><?= $project['end_date'] ? e(date('M j, Y', strtotime($project['end_date']))) : 'Not set' ?></strong></div><div class="project-progress"><div class="progress-track"><span style="width:<?= $progress ?>%"></span></div><small><?= $progress ?>% <span><?= (int) $project['completed_count'] ?>/<?= (int) $project['task_count'] ?> tasks done</span></small></div></a><?php endforeach; ?></div><?php endif; ?>
                </section>
                <?php if (in_array($role, ['admin', 'project_manager'], true)): ?>
                <section class="panel" id="new-project"><div class="panel-heading"><div><p class="eyebrow">GET STARTED</p><h2>Create a project</h2></div></div>
                    <form method="post" class="form-grid">
                        <?= csrf_field() ?><input type="hidden" name="action" value="create_project"><input type="hidden" name="return_to" value="index.php?view=projects">
                        <label class="span-2">Project name<input name="name" maxlength="180" required placeholder="e.g. Website relaunch"></label>
                        <label>Description<textarea name="description" rows="3" placeholder="What does success look like?"></textarea></label>
                        <?php if ($role === 'admin'): ?><label>Project manager<select name="manager_id" required><?php $managers = db()->query("SELECT id,name FROM users WHERE status='active' AND role IN ('admin','project_manager') ORDER BY name")->fetchAll(); foreach ($managers as $manager): ?><option value="<?= (int) $manager['id'] ?>" <?= (int) $manager['id'] === $userId ? 'selected' : '' ?>><?= e($manager['name']) ?></option><?php endforeach; ?></select></label><?php else: ?><input type="hidden" name="manager_id" value="<?= $userId ?>"><?php endif; ?>
                        <label>Start date<input type="date" name="start_date"></label><label>End date<input type="date" name="end_date"></label>
                        <label>Priority<select name="priority"><option>Medium</option><option>Low</option><option>High</option><option>Urgent</option></select></label>
                        <label>Status<select name="status"><option>Planned</option><option>Active</option><option>On Hold</option><option>Completed</option></select></label>
                        <label class="span-2">Team members<select name="members[]" multiple size="4"><?php foreach ($members as $member): ?><option value="<?= (int) $member['id'] ?>"><?= e($member['name']) ?></option><?php endforeach; ?></select><span class="hint">Hold Ctrl (Windows) or Command (Mac) to choose multiple people.</span></label>
                        <div class="form-actions span-2"><button class="button button-primary" type="submit">Create project</button></div>
                    </form>
                </section>
                <?php endif; ?>

            <?php elseif ($view === 'project'): ?>
                <?php if (!$selectedProject): ?><section class="panel empty-state"><h2>Project not found</h2><p>You may not have access to this project.</p><a class="button button-secondary" href="index.php?view=projects">Back to projects</a></section>
                <?php else: $projectTasks = array_values(array_filter($tasks, fn($t) => (int) $t['project_id'] === (int) $selectedProject['id'])); $canManage = in_array($role, ['admin', 'project_manager'], true); ?>
                    <div class="page-intro"><p class="muted"><?= e($selectedProject['description'] ?: 'No project description.') ?></p><span class="status-pill <?= task_status_class($selectedProject['status']) ?>"><?= e($selectedProject['status']) ?></span></div>
                    <section class="stats-grid stats-compact"><article class="stat-card"><strong><?= count($projectTasks) ?></strong><span class="stat-label">Tasks</span></article><article class="stat-card"><strong><?= count(array_filter($projectTasks, fn($t) => $t['status'] === 'Completed')) ?></strong><span class="stat-label">Completed</span></article><article class="stat-card"><strong><?= count($projectTeam) ?></strong><span class="stat-label">Team members</span></article><article class="stat-card"><strong><?= $selectedProject['end_date'] ? e(date('M j', strtotime($selectedProject['end_date']))) : '—' ?></strong><span class="stat-label">Due date</span></article></section>
                    <div class="content-grid project-detail-grid"><section class="panel panel-wide"><div class="panel-heading"><div><p class="eyebrow">DELIVERABLES</p><h2>Project tasks</h2></div><?php if ($canManage): ?><a class="button button-primary button-small" href="#new-task">＋ Add task</a><?php endif; ?></div><?php if (!$projectTasks): ?><div class="empty-state compact"><h3>No tasks yet</h3><p>Add the first task and assign an owner.</p></div><?php else: ?><div class="table-wrap"><table><thead><tr><th>Task</th><th>Assignee</th><th>Due date</th><th>Priority</th><th>Status</th></tr></thead><tbody><?php foreach ($projectTasks as $task): ?><tr><td><a class="table-primary" href="index.php?view=task&id=<?= (int) $task['id'] ?>"><?= e($task['title']) ?></a></td><td><?= e($task['assignee_name'] ?? 'Unassigned') ?></td><td class="<?= is_overdue($task) ? 'date-overdue' : '' ?>"><?= $task['due_date'] ? e(date('M j, Y', strtotime($task['due_date']))) : '—' ?></td><td><span class="priority <?= priority_class($task['priority']) ?>"><?= e($task['priority']) ?></span></td><td><span class="status-pill <?= task_status_class($task['status']) ?>"><?= e($task['status']) ?></span></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
                        <aside class="panel"><div class="panel-heading"><div><p class="eyebrow">PROJECT TEAM</p><h2>People</h2></div></div><div class="people-list"><div class="person-row"><span class="avatar avatar-purple"><?= e(strtoupper(substr($selectedProject['manager_name'], 0, 1))) ?></span><span><strong><?= e($selectedProject['manager_name']) ?></strong><small>Project manager</small></span></div><?php foreach ($projectTeam as $member): if ((int) $member['id'] === (int) $selectedProject['manager_id']) continue; ?><div class="person-row"><span class="avatar avatar-blue"><?= e(strtoupper(substr($member['name'], 0, 1))) ?></span><span><strong><?= e($member['name']) ?></strong><small><?= e(role_name($member['role'])) ?></small></span></div><?php endforeach; ?></div><div class="project-meta-box"><span>Priority</span><strong class="priority <?= priority_class($selectedProject['priority']) ?>"><?= e($selectedProject['priority']) ?></strong><span>Timeline</span><strong><?= $selectedProject['start_date'] ? e(date('M j', strtotime($selectedProject['start_date']))) : '—' ?> → <?= $selectedProject['end_date'] ? e(date('M j, Y', strtotime($selectedProject['end_date']))) : '—' ?></strong></div></aside></div>
                    <?php if ($canManage): ?><section class="panel"><div class="panel-heading"><div><p class="eyebrow">PROJECT TEAM</p><h2>Manage members</h2></div></div><form method="post" class="form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="update_members"><input type="hidden" name="project_id" value="<?= (int) $selectedProject['id'] ?>"><input type="hidden" name="return_to" value="index.php?view=project&id=<?= (int) $selectedProject['id'] ?>"><label class="span-2">Team members<select name="members[]" multiple size="5"><?php $currentMemberIds = array_map(fn($person) => (int) $person['id'], $projectTeam); foreach ($members as $member): ?><option value="<?= (int) $member['id'] ?>" <?= in_array((int) $member['id'], $currentMemberIds, true) ? 'selected' : '' ?>><?= e($member['name']) ?></option><?php endforeach; ?></select><span class="hint">Removing someone also clears their task assignments in this project.</span></label><div class="form-actions span-2"><button class="button button-secondary" type="submit">Save team</button></div></form></section><section class="panel" id="new-task"><div class="panel-heading"><div><p class="eyebrow">NEXT STEP</p><h2>Add a task</h2></div></div><form method="post" class="form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="create_task"><input type="hidden" name="project_id" value="<?= (int) $selectedProject['id'] ?>"><input type="hidden" name="return_to" value="index.php?view=project&id=<?= (int) $selectedProject['id'] ?>"><label class="span-2">Task title<input name="title" maxlength="180" required placeholder="What needs to get done?"></label><label class="span-2">Description<textarea name="description" rows="3"></textarea></label><label>Assign to<select name="assigned_to"><option value="0">Unassigned</option><?php foreach ($projectTeam as $member): ?><option value="<?= (int) $member['id'] ?>"><?= e($member['name']) ?></option><?php endforeach; ?></select></label><label>Priority<select name="priority"><option>Medium</option><option>Low</option><option>High</option><option>Urgent</option></select></label><label>Start date<input type="date" name="start_date"></label><label>Due date<input type="date" name="due_date"></label><div class="form-actions span-2"><button class="button button-primary" type="submit">Create task</button></div></form></section>
                    <section class="panel"><div class="panel-heading"><div><p class="eyebrow">PROJECT SETTINGS</p><h2>Update project</h2></div></div><form method="post" class="form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="update_project"><input type="hidden" name="project_id" value="<?= (int) $selectedProject['id'] ?>"><label class="span-2">Project name<input name="name" maxlength="180" required value="<?= e($selectedProject['name']) ?>"></label><label class="span-2">Description<textarea name="description" rows="3"><?= e($selectedProject['description']) ?></textarea></label><label>Start date<input type="date" name="start_date" value="<?= e($selectedProject['start_date']) ?>"></label><label>End date<input type="date" name="end_date" value="<?= e($selectedProject['end_date']) ?>"></label><label>Priority<select name="priority"><?php foreach (['Low','Medium','High','Urgent'] as $option): ?><option <?= $selectedProject['priority'] === $option ? 'selected' : '' ?>><?= $option ?></option><?php endforeach; ?></select></label><label>Status<select name="status"><?php foreach (['Planned','Active','On Hold','Completed'] as $option): ?><option <?= $selectedProject['status'] === $option ? 'selected' : '' ?>><?= $option ?></option><?php endforeach; ?></select></label><div class="form-actions span-2"><button class="button button-secondary" type="submit">Save project changes</button></div></form></section><?php endif; ?>
                <?php endif; ?>

            <?php elseif ($view === 'tasks'): ?>
                <div class="page-intro"><p class="muted">Keep track of assignments, priorities, and deadlines.</p></div><section class="panel"><?php if (!$tasks): ?><div class="empty-state"><div class="empty-icon">☷</div><h3>No tasks to show</h3><p>Tasks assigned to you or your projects will appear here.</p></div><?php else: ?><div class="table-wrap"><table><thead><tr><th>Task</th><th>Project</th><th>Assignee</th><th>Due date</th><th>Priority</th><th>Status</th></tr></thead><tbody><?php foreach ($tasks as $task): ?><tr><td><a class="table-primary" href="index.php?view=task&id=<?= (int) $task['id'] ?>"><?= e($task['title']) ?></a></td><td><?= e($task['project_name']) ?></td><td><?= e($task['assignee_name'] ?? 'Unassigned') ?></td><td class="<?= is_overdue($task) ? 'date-overdue' : '' ?>"><?= $task['due_date'] ? e(date('M j, Y', strtotime($task['due_date']))) : '—' ?><?= is_overdue($task) ? '<small class="overdue-label"> Overdue</small>' : '' ?></td><td><span class="priority <?= priority_class($task['priority']) ?>"><?= e($task['priority']) ?></span></td><td><span class="status-pill <?= task_status_class($task['status']) ?>"><?= e($task['status']) ?></span></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>

            <?php elseif ($view === 'task'): ?>
                <?php if (!$selectedTask): ?><section class="panel empty-state"><h2>Task not found</h2><p>You may not have access to this task.</p><a class="button button-secondary" href="index.php?view=tasks">Back to tasks</a></section>
                <?php else: $canUpdateTask = $role !== 'team_member' || (int) $selectedTask['assigned_to'] === $userId; ?>
                    <div class="page-intro"><p class="muted">In <a href="index.php?view=project&id=<?= (int) $selectedTask['project_id'] ?>"><?= e($selectedTask['project_name']) ?></a></p><span class="priority <?= priority_class($selectedTask['priority']) ?>"><?= e($selectedTask['priority']) ?> priority</span></div>
                    <div class="content-grid task-detail-grid"><section class="panel panel-wide"><div class="task-detail-heading"><div><p class="eyebrow">TASK DETAILS</p><h2><?= e($selectedTask['title']) ?></h2></div><span class="status-pill <?= task_status_class($selectedTask['status']) ?>"><?= e($selectedTask['status']) ?></span></div><p class="task-description"><?= nl2br(e($selectedTask['description'] ?: 'No description provided.')) ?></p><div class="task-facts"><div><span>Assignee</span><strong><?= e($selectedTask['assignee_name'] ?? 'Unassigned') ?></strong></div><div><span>Due date</span><strong class="<?= is_overdue($selectedTask) ? 'date-overdue' : '' ?>"><?= $selectedTask['due_date'] ? e(date('M j, Y', strtotime($selectedTask['due_date']))) : 'Not set' ?></strong></div><div><span>Started</span><strong><?= $selectedTask['start_date'] ? e(date('M j, Y', strtotime($selectedTask['start_date']))) : 'Not set' ?></strong></div></div>
                        <?php if ($canUpdateTask): ?><form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="update_task_status"><input type="hidden" name="task_id" value="<?= (int) $selectedTask['id'] ?>"><label for="task-status">Update status</label><select id="task-status" name="status"><?php foreach (['To Do','In Progress','Under Review','Completed'] as $option): ?><option <?= $selectedTask['status'] === $option ? 'selected' : '' ?>><?= $option ?></option><?php endforeach; ?></select><button class="button button-secondary button-small">Save status</button></form><?php endif; ?>
                        <div class="section-divider" id="files"></div><div class="panel-heading"><div><p class="eyebrow">SHARED FILES</p><h3>Attachments</h3></div></div><?php if ($taskFiles): ?><div class="file-list"><?php foreach ($taskFiles as $file): ?><a class="file-row" href="index.php?download=<?= (int) $file['id'] ?>"><span class="file-icon">↧</span><span><strong><?= e($file['file_name']) ?></strong><small><?= e($file['uploader_name']) ?> · <?= e(number_format((int) $file['file_size'] / 1024)) ?> KB</small></span><span class="file-download">Download</span></a><?php endforeach; ?></div><?php else: ?><p class="muted small">No files attached yet.</p><?php endif; ?><form method="post" enctype="multipart/form-data" class="upload-form"><?= csrf_field() ?><input type="hidden" name="action" value="upload_file"><input type="hidden" name="task_id" value="<?= (int) $selectedTask['id'] ?>"><label class="file-input-label">Choose file<input type="file" name="attachment" required accept=".pdf,.doc,.docx,.xls,.xlsx,.png,.jpg,.jpeg,.txt,.zip"></label><span class="hint">10 MB maximum</span><button class="button button-secondary button-small">Upload</button></form>
                        <div class="section-divider" id="comments"></div><div class="panel-heading"><div><p class="eyebrow">TEAM CONVERSATION</p><h3>Comments</h3></div></div><form method="post" class="comment-form"><?= csrf_field() ?><input type="hidden" name="action" value="add_comment"><input type="hidden" name="task_id" value="<?= (int) $selectedTask['id'] ?>"><textarea name="comment" rows="3" required maxlength="4000" placeholder="Share an update or ask a question..."></textarea><button class="button button-primary button-small">Post comment</button></form><div class="comment-list"><?php foreach ($taskComments as $comment): ?><article class="comment"><span class="avatar avatar-blue"><?= e(strtoupper(substr($comment['user_name'], 0, 1))) ?></span><div><div class="comment-meta"><strong><?= e($comment['user_name']) ?></strong><time><?= e(date('M j, Y · g:i a', strtotime($comment['created_at']))) ?></time></div><p><?= nl2br(e($comment['comment'])) ?></p></div></article><?php endforeach; ?><?php if (!$taskComments): ?><p class="muted small">Start the conversation with the first comment.</p><?php endif; ?></div>
                    </section><aside class="panel"><div class="panel-heading"><div><p class="eyebrow">TASK AT A GLANCE</p><h2>Details</h2></div></div><div class="project-meta-box"><span>Project</span><strong><a href="index.php?view=project&id=<?= (int) $selectedTask['project_id'] ?>"><?= e($selectedTask['project_name']) ?></a></strong><span>Priority</span><strong class="priority <?= priority_class($selectedTask['priority']) ?>"><?= e($selectedTask['priority']) ?></strong><span>Created</span><strong><?= e(date('M j, Y', strtotime($selectedTask['created_at']))) ?></strong></div></aside></div>
                <?php endif; ?>

            <?php elseif ($view === 'users' && $role === 'admin'):
                $allUsers = db()->query('SELECT id,name,email,role,status,created_at FROM users ORDER BY created_at DESC')->fetchAll();
            ?>
                <div class="page-intro"><p class="muted">Manage access and responsibilities across your workspace.</p></div><section class="panel"><div class="panel-heading"><div><p class="eyebrow">WORKSPACE ACCESS</p><h2>Add a user</h2></div></div><form method="post" class="form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="add_user"><input type="hidden" name="return_to" value="index.php?view=users"><label>Name<input name="name" required maxlength="120"></label><label>Email<input type="email" name="email" required maxlength="190"></label><label>Password<input type="password" name="password" required minlength="10" autocomplete="new-password"><span class="hint">At least 10 characters</span></label><label>Role<select name="role"><option value="team_member">Team member</option><option value="project_manager">Project manager</option><option value="admin">Administrator</option></select></label><div class="form-actions span-2"><button class="button button-primary">Add user</button></div></form></section>
                <section class="panel"><div class="panel-heading"><div><p class="eyebrow">PEOPLE</p><h2><?= count($allUsers) ?> accounts</h2></div></div><div class="table-wrap"><table><thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Status</th><th>Joined</th><th></th></tr></thead><tbody><?php foreach ($allUsers as $person): ?><tr><td class="table-primary"><?= e($person['name']) ?></td><td><?= e($person['email']) ?></td><td><?= e(role_name($person['role'])) ?></td><td><span class="status-pill <?= $person['status'] === 'active' ? 'status-completed' : 'status-hold' ?>"><?= e(ucfirst($person['status'])) ?></span></td><td><?= e(date('M j, Y', strtotime($person['created_at']))) ?></td><td><?php if ((int) $person['id'] !== $userId): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="toggle_user"><input type="hidden" name="user_id" value="<?= (int) $person['id'] ?>"><button class="button button-quiet button-small"><?= $person['status'] === 'active' ? 'Deactivate' : 'Reactivate' ?></button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div></section>

            <?php elseif ($view === 'reports' && in_array($role, ['admin', 'project_manager'], true)):
                $total = count($tasks); $completed = count(array_filter($tasks, fn($t) => $t['status'] === 'Completed')); $late = count(array_filter($tasks, 'is_overdue'));
            ?>
                <div class="page-intro"><p class="muted">A snapshot of delivery progress, completed work, and approaching deadlines.</p><a class="button button-secondary" href="index.php?export=tasks">↓ Export tasks CSV</a></div><section class="stats-grid stats-compact"><article class="stat-card"><strong><?= count($projects) ?></strong><span class="stat-label">Projects</span></article><article class="stat-card"><strong><?= $total ?></strong><span class="stat-label">Total tasks</span></article><article class="stat-card"><strong><?= $completed ?></strong><span class="stat-label">Completed</span></article><article class="stat-card"><strong><?= $late ?></strong><span class="stat-label">Overdue</span></article></section><section class="panel"><div class="panel-heading"><div><p class="eyebrow">PROJECT DELIVERY</p><h2>Progress by project</h2></div></div><?php if (!$projects): ?><p class="muted">No project data available.</p><?php else: ?><div class="table-wrap"><table><thead><tr><th>Project</th><th>Manager</th><th>Deadline</th><th>Progress</th><th>Status</th></tr></thead><tbody><?php foreach ($projects as $project): $progress = progress_percent($project); ?><tr><td><a class="table-primary" href="index.php?view=project&id=<?= (int) $project['id'] ?>"><?= e($project['name']) ?></a></td><td><?= e($project['manager_name']) ?></td><td><?= $project['end_date'] ? e(date('M j, Y', strtotime($project['end_date']))) : '—' ?></td><td><div class="progress-wrap report-progress"><span class="progress-track"><span style="width:<?= $progress ?>%"></span></span><small><?= $progress ?>%</small></div></td><td><span class="status-pill <?= task_status_class($project['status']) ?>"><?= e($project['status']) ?></span></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>

            <?php elseif ($view === 'activity' && $role === 'admin'):
                $activity = db()->query('SELECT a.*, u.name AS user_name FROM activity_logs a LEFT JOIN users u ON u.id=a.user_id ORDER BY a.created_at DESC LIMIT 100')->fetchAll();
            ?>
                <div class="page-intro"><p class="muted">Recent actions recorded across the workspace.</p></div><section class="panel"><div class="activity-list"><?php foreach ($activity as $item): ?><article class="activity-row"><span class="activity-dot"></span><div><strong><?= e($item['action']) ?></strong><p><?= e($item['description']) ?></p><small><?= e($item['user_name'] ?? 'Former user') ?> · <?= e(date('M j, Y · g:i a', strtotime($item['created_at']))) ?></small></div></article><?php endforeach; ?><?php if (!$activity): ?><p class="muted">No activity has been recorded yet.</p><?php endif; ?></div></section>

            <?php elseif ($view === 'notifications'):
                $stmt = db()->prepare('SELECT * FROM notifications WHERE user_id=? ORDER BY created_at DESC LIMIT 100'); $stmt->execute([$userId]); $notifications = $stmt->fetchAll();
            ?>
                <div class="page-intro"><p class="muted">Project assignments, task updates, and team comments.</p></div><section class="panel"><?php if (!$notifications): ?><div class="empty-state"><div class="empty-icon">♧</div><h3>You're all caught up</h3><p>New updates for your work will appear here.</p></div><?php else: ?><div class="notification-list"><?php foreach ($notifications as $notification): ?><article class="notification-row <?= $notification['is_read'] ? '' : 'unread' ?>"><span class="notification-dot"></span><div class="notification-main"><strong><?= e($notification['title']) ?></strong><p><?= e($notification['message']) ?></p><small><?= e(date('M j, Y · g:i a', strtotime($notification['created_at']))) ?></small></div><?php if ($notification['link']): ?><a class="button button-quiet button-small" href="<?= e($notification['link']) ?>">Open</a><?php endif; ?><?php if (!$notification['is_read']): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="mark_notification"><input type="hidden" name="notification_id" value="<?= (int) $notification['id'] ?>"><button class="button button-quiet button-small">Mark read</button></form><?php endif; ?></article><?php endforeach; ?></div><?php endif; ?></section>
            <?php endif; ?>
            <footer class="page-footer">ProjectFlow <span>·</span> Keep your team moving forward.</footer>
        </div>
    </main>
</div>
</body>
</html>
