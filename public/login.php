<?php
require_once './config.php';
require_once './databaseConnector.php';

session_start();
header('Content-Type: application/json');
header("Access-Control-Allow-Origin: https://$LoginDomain");
header("Access-Control-Allow-Credentials: true");




$input = json_decode(file_get_contents("php://input"), true);

// Login
$username = $input['username'];
$passwordHash = $input['password']; // Hash kommt schon vom Client

if (isset($input['username']) && isset($input['password'])) {
    if ($UseStaticLogin) {
        // Prüfen ob User existiert
        if (isset($USERS[$username]) && $USERS[$username]['password'] === $passwordHash) {
            $_SESSION['username'] = $username;
            echo json_encode(['success' => true, 'message' => 'Login erfolgreich']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Ungültiger Benutzername oder Passwort']);
        }

        exit;

    } elseif ($UseDatabaseAuth) {
        // Datenbank-Authentifizierung
        if (loginUser($username, $passwordHash)) {
            $_SESSION['username'] = $username;
            echo json_encode(['success' => true, 'message' => 'Login erfolgreich']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Ungültiger Benutzername oder Passwort']);
        }

        exit;
    }
} elseif (isset($input['action']) && $input['action'] === 'logout') {
    session_destroy();
    echo json_encode(['success' => true, 'message' => 'Abgemeldet']);
    exit;
}


// Logout
if (isset($input['action']) && $input['action'] === 'logout') {
    session_destroy();
    echo json_encode(['success' => true, 'message' => 'Abgemeldet']);
    exit;
}

// Session-Check
if (isset($_SESSION['username'])) {
    echo json_encode(['loggedin' => true, 'user' => $_SESSION['username']]);
} else {
    echo json_encode(['loggedin' => false]);
}
