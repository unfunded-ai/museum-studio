<?php
declare(strict_types=1);

// Settings, Selling saves Paper (owner request, 14 October 2026): a valid
// choice is kept through the real settings handler, an unknown size is
// ignored, and paperwork follows the saved choice over the country's paper.
require __DIR__.'/secondary_currency_settings_test.php';

verify(studio_paper(1, 'CA') === 'letter', 'A Canadian studio without a saved choice prints on US Letter');
save(['paper_size' => 'A4']);
verify($GLOBALS['last_flash'][0] === 'success' && studio_setting(1, 'paper_size') === 'A4', 'A Canadian studio can choose A4');
verify(studio_paper(1, 'CA') === 'A4', 'A saved A4 choice wins over the country');
save(['paper_size' => 'B5']);
verify(studio_setting(1, 'paper_size') === 'A4', 'An unknown paper size is ignored');
save(['paper_size' => 'letter']);
verify(studio_setting(1, 'paper_size') === 'letter' && studio_paper(1, 'CA') === 'letter', 'Choosing US Letter again is kept');
verify($original === [$pdo->query('SELECT * FROM artworks')->fetchAll(), $pdo->query('SELECT * FROM sales')->fetchAll()], 'Saving Paper never rewrites artwork or sale money');
echo "Selling Paper save passed.\n";
