<?php
// Converts `script -T timing typescript` output to an asciicast v2 file (asciinema format) without asciinema:
//   php tests/e2e/typescript2cast.php <timing> <typescript> <cols> <rows> > demo.cast
[$self, $timingFile, $tsFile, $cols, $rows] = $argv + [3 => 120, 4 => 36];
$data = (string) file_get_contents($tsFile);
// the first line of a typescript is "Script started on ..."
$offset = strpos($data, "\n") + 1;
echo json_encode(['version' => 2, 'width' => (int) $cols, 'height' => (int) $rows, 'timestamp' => time(), 'env' => ['TERM' => 'xterm-256color', 'SHELL' => '/bin/sh'], 'title' => 'Exponential Installer'], JSON_UNESCAPED_SLASHES), "\n";
$t = 0.0;
foreach (file($timingFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
    $parts = preg_split('/\s+/', trim($line));
    if (count($parts) < 2) {
        continue;
    }
    // classic format "delay bytes", advanced "O delay bytes"
    if (!is_numeric($parts[0])) {
        if ($parts[0] !== 'O') {
            continue;
        }
        array_shift($parts);
    }
    $t += (float) $parts[0];
    $chunk = substr($data, $offset, (int) $parts[1]);
    $offset += (int) $parts[1];
    echo json_encode([round($t, 6), 'o', mb_convert_encoding($chunk, 'UTF-8', 'UTF-8')], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
}
