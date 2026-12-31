<?php

use App\Models\Config;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    private array $configs = ['nano_address', 'nano_rpc_url'];

    public function up(): void
    {
        // Fresh installs seed configs after migrations; avoid pre-creating a duplicate.
        if (Config::exists()) {
            foreach ($this->configs as $name) {
                Config::firstOrCreate(['name' => $name], ['value' => null]);
            }
        }
    }

    public function down(): void
    {
        Config::whereIn('name', $this->configs)->delete();
    }
};
