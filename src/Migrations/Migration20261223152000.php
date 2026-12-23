<?php

declare(strict_types=1);

namespace App\Migrations;

use Fraym\BaseObject\BaseMigration;

class Migration20261223152000 extends BaseMigration
{
    public function up(): bool
    {
        return $this->executeSql();
    }

    public function down(): bool
    {
        return true;
    }
}
