<?php
$host = '192.168.56.103';
$username = 'expense_user';
$password = '12345';
$database = 'budget_tracker'; // Updated to the new database

$conn = new mysqli($host, $username, $password, $database);

if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}
?>