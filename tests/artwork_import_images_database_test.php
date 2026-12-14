<?php
declare(strict_types=1);

// Expose the image-import acceptance scenario to the all-tests discovery runner.
// Reuse the isolated migration database lifecycle, tenant fixtures and cleanup.
require __DIR__.'/migration_database_test.php';
