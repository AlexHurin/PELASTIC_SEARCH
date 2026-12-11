<?php
/**
 * PElastic Search - Environment Compatibility Checker
 * Run this script via CLI or Browser to verify if your server meets all requirements.
 */

$isCli = (php_sapi_name() === 'cli');

function printResult(string $title, bool $passed, string $message = '', bool $isRequired = true): void
{
    global $isCli;

    $status = $passed ? '✅ OK' : ($isRequired ? '❌ ERROR' : '⚠️ WARNING');
    $color = $passed ? "\033[32m" : ($isRequired ? "\033[31m" : "\033[33m");
    $reset = "\033[0m";

    if ($isCli) {
        echo "{$color}[$status]{$reset} $title";
        if ($message) {
            echo " - $message";
        }
        echo "\n";
    } else {
        $colorHex = $passed ? 'green' : ($isRequired ? 'red' : 'orange');
        echo "<div style='margin-bottom:10px;'><strong style='color:$colorHex;'>[$status]</strong> <b>$title</b>";
        if ($message) {
            echo " <span style='color:#555;'>- $message</span>";
        }
        echo "</div>";
    }
}

if (!$isCli) {
    echo "<html><body style='font-family: sans-serif; padding: 20px;'><h2>PElastic Search - Environment Check</h2>";
} else {
    echo "\n=== PElastic Search Environment Check ===\n\n";
}

$allCriticalPassed = true;

// 1. Check PHP Version
$minPhpVersion = '8.0.0';
$currentPhpVersion = PHP_VERSION;
$phpPassed = version_compare($currentPhpVersion, $minPhpVersion, '>=');
if (!$phpPassed)
    $allCriticalPassed = false;
printResult('PHP Version', $phpPassed, "Current: $currentPhpVersion (Required: >= $minPhpVersion)");

// 2. Critical Extensions
$criticalExtensions = [
    'pdo' => 'Required for all database and storage operations.',
    'json' => 'Required for storing document metadata mapping.',
    'mbstring' => 'Required for proper UTF-8 tokenization and string lengths.'
];

foreach ($criticalExtensions as $ext => $reason) {
    $passed = extension_loaded($ext);
    if (!$passed)
        $allCriticalPassed = false;
    printResult("Extension: $ext", $passed, $reason);
}

// 3. Optional but highly recommended Storage/Feature Extensions
$optionalExtensions = [
    'pdo_sqlite' => 'Required if you want to use the high-performance local SQLite (WAL) storage.',
    'pdo_mysql' => 'Required if you plan to use MySQL as your storage or index source.',
    'intl' => 'Recommended for Unicode NFC normalization (macOS NFD fix) and non-Cyrillic script transliteration.',
    'iconv' => 'Recommended for extended legacy encodings (MacCyrillic, CP1250, etc.) and malformed UTF-8 repair.'
];

if ($isCli) {
    echo "\n--- Optional / Specific Features ---\n";
} else {
    echo "<h3>Optional / Specific Features</h3>";
}

foreach ($optionalExtensions as $ext => $reason) {
    $passed = extension_loaded($ext);
    printResult("Extension: $ext", $passed, $reason, false); // Required = false
}

// 4. File System Permissions (Only if testing SQLite indexing)
$storageDir = __DIR__;
$isWritable = is_writable($storageDir);
printResult("Directory Permissions", $isWritable, "Ensures the library can create SQLite files in: $storageDir", false);

if ($isCli) {
    echo "\n============================================\n";
    if ($allCriticalPassed) {
        echo "\033[32mSUCCESS: Your environment is compatible with PElastic Search!\033[0m\n\n";
    } else {
        echo "\033[31mFAILURE: Please fix the errors above before using the library.\033[0m\n\n";
    }
} else {
    echo "<hr>";
    if ($allCriticalPassed) {
        echo "<h3 style='color:green;'>SUCCESS: Your environment is compatible with PElastic Search!</h3>";
    } else {
        echo "<h3 style='color:red;'>FAILURE: Please fix the errors above before using the library.</h3>";
    }
    echo "</body></html>";
}
