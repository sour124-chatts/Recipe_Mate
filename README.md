# ProjectFlow — PHP & MySQL Project Management

A responsive project management website built with PHP 8.1+, PDO, and MySQL/MariaDB. It is designed to run locally with XAMPP and phpMyAdmin.

## Included

- Secure sign-in, PHP sessions, password hashing, and first-admin setup
- Administrator, project manager, and team member roles
- Project creation, ownership, membership, status, dates, and priority
- Task assignment, due dates, status updates, and overdue indicators
- Task comments, private file storage with authenticated downloads, and notifications
- Dashboards, project progress reports, task CSV export, and an admin activity log
- Responsive layout with no JavaScript framework or Composer packages

## Run with XAMPP and phpMyAdmin

1. Copy the project-management-system folder into XAMPP's htdocs directory. For example: C:\xampp\htdocs\project-management-system.
2. Open the XAMPP Control Panel and start Apache and MySQL.
3. Open http://localhost/phpmyadmin, create a database named project_management, and use the utf8mb4_unicode_ci collation.
4. Select the new database, choose Import, and import database.sql.
   - Import this file into a new, empty database. It drops and recreates the app tables when run.
5. Open config.php and set DB_HOST, DB_NAME, DB_USER, and DB_PASS to your local MySQL values. XAMPP commonly uses root with an empty password on a local machine.
6. Visit http://localhost/project-management-system/setup.php and create the first administrator. The setup page closes after the first user is created.
7. Sign in, then use Users to add project managers and team members.

If you change the folder name in htdocs, use that folder name in the local URL. If uploads are needed, Apache/PHP must be allowed to write to storage/uploads.

## Database and file notes

- database.sql contains the complete schema. The app does not auto-create or migrate database tables.
- Uploaded files are stored under storage/uploads with random internal names. Downloads are routed through the signed-in app and project access checks.
- The default database credentials in config.php are intended only for a local XAMPP installation. Use a dedicated MySQL account, a strong password, HTTPS, and server-level PHP configuration for deployment.
- Apache must allow .htaccess overrides for directory listing and upload execution protections to apply.

## Roles

- Administrator: manage users, view all projects, and access activity and reports.
- Project manager: create projects and tasks, assign team members, and view reports for accessible projects.
- Team member: view assigned tasks, update their status, comment, and upload or download files on tasks they can access.
