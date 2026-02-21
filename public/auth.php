<?php
// auth.php
session_start();

// Optional: sichere Cookies, HTTPS-only
// session_set_cookie_params([
//     'secure' => true,       // nur HTTPS
//     'httponly' => true,     // JS nicht zugänglich
//     'samesite' => 'Strict'  // CSRF-Schutz
// ]);

// Prüfen, ob User eingeloggt ist
if(!isset($_SESSION['username'])) {
    http_response_code(401); // Unauthorized
    echo json_encode([
        'success' => false,
        'message' => 'Nicht eingeloggt'
    ]);
    exit; // Script stoppen
}
?>
