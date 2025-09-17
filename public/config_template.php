<?php

$LoginDomain = 'example.com'; // Domain für Login-Cookies

$USERS = [
    "admin" => hash('sha256', 'admin123'),
    "user1" => hash('sha256', 'passwort1'),
    "user2" => hash('sha256', 'geheim')
];