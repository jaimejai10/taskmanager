
<?php

session_start();

require_once __DIR__ . "/../DB_connection.php";


/**
 * Handle failed login attempts.
 */
function loginFailed(
    string $message = "Invalid username or password."
): void {

    $_SESSION['login_error'] = $message;

    header("Location: ../login.php");
    exit;
}


// Only accept POST requests.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

    header("Location: ../login.php");
    exit;
}


// Validate CSRF token.
$token = $_POST['csrf_token'] ?? '';

if (
    !is_string($token) ||
    empty($_SESSION['login_csrf']) ||
    !hash_equals($_SESSION['login_csrf'], $token)
) {

    loginFailed("Your session expired. Please try again.");
}


// Get submitted credentials.
$username = trim($_POST['username'] ?? '');
$password = $_POST['password'] ?? '';

if (
    $username === '' ||
    $password === '' ||
    strlen($username) > 100
) {

    loginFailed();
}


try {

    // Find user account.
    $sql = "
        SELECT
            user_id,
            username,
            password,
            role,
            full_name
        FROM users
        WHERE username = :username
        LIMIT 1
    ";

    $stmt = $conn->prepare($sql);

    $stmt->execute([
        'username' => $username
    ]);

    $user = $stmt->fetch(PDO::FETCH_ASSOC);


    // Verify password.
    if (
        !$user ||
        !password_verify($password, $user['password'])
    ) {

        loginFailed();
    }


    // Identify user role.
    $role = strtolower(trim($user['role'] ?? ''));


    // Assign permissions and redirect destination.
    if ($role === 'admin') {

        $accessRole = 'admin';

        $redirectPage = "../mis/admin-dashboard.php";


    } elseif ($role === 'mishead') {

        $accessRole = 'admin';

        $redirectPage = "../mis/user-dashboard.php";


    } elseif ($role === 'misuser') {

        $accessRole = 'technician';

        $redirectPage = "../mis/user-dashboard.php";


    } elseif ($role === 'sharedservice') {

        $accessRole = 'sharedservice';

        $redirectPage = "../mis/shared-equipment-issuance.php";


    } else {

        loginFailed(
            "This account does not have an authorized system role."
        );
    }


    // Regenerate session ID after successful authentication.
    session_regenerate_id(true);


    // Store user session.
    $_SESSION['user_id'] = $user['user_id'];

    $_SESSION['username'] = $user['username'];

    $_SESSION['full_name'] = $user['full_name'];

    $_SESSION['role'] = $role;

    $_SESSION['access_role'] = $accessRole;


    // Clear login tokens and errors.
    unset(
        $_SESSION['login_csrf'],
        $_SESSION['login_error']
    );


    // Redirect based on designated role.
    header("Location: " . $redirectPage);
    exit;


} catch (PDOException $e) {

    // Log technical error without exposing database details.
    error_log("MIS login error: " . $e->getMessage());

    loginFailed(
        "Unable to sign in right now. Please try again later."
    );
}
