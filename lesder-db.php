
<?php

$host = "sql113.infinityfree.com";
$port = 3306;
$dbname = "if0_43688347_aitamslack";
$username = "if0_43668347";
$password = "yajmen1729";

try {

    $conn = new PDO(
        "mysql:host=$host;port=$port;dbname=$dbname;charset=utf8mb4",
        $username,
        $password
    );

    $conn->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );

} catch (PDOException $e) {

    die("Database connection failed.");

}

?>
