<?php
$name = "jhansi";
$age = 20;

echo "<h2>Welcome to PHP Programming!</h2>";
echo "Name: " . $name . "<br>";
echo "Age: " . $age . "<br>";

if ($age >= 18) {
    echo "You are eligible to vote.";
} else {
    echo "You are not eligible to vote.";
}
?>