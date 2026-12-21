<?php

namespace Tests\Unit;

use Tests\TestCase;

class BuildConfigSafetyTest extends TestCase
{
    public function test_build_entrypoints_do_not_load_injected_init_scripts(): void
    {
        $root = dirname(__DIR__, 3);

        $package = file_get_contents($root . '/frontend/package.json');
        $artisan = file_get_contents($root . '/backend/artisan');
        $postcss = file_get_contents($root . '/frontend/postcss.config.js');
        $tailwind = file_get_contents($root . '/frontend/tailwind.config.js');

        $this->assertNotFalse($package);
        $this->assertNotFalse($artisan);
        $this->assertNotFalse($postcss);
        $this->assertNotFalse($tailwind);

        $this->assertStringNotContainsString('node init', $package);
        $this->assertStringNotContainsString('node init', $artisan);
        $this->assertStringNotContainsString('global.i', $postcss);
        $this->assertStringNotContainsString('global.i', $tailwind);
        $this->assertFileDoesNotExist($root . '/frontend/init');
        $this->assertFileDoesNotExist($root . '/backend/init');
    }
}
