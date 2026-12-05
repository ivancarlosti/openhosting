<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use OpenHosting\Support\Template;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TemplateTest extends TestCase
{
    public function testReplacesPlaceholdersAndRendersBooleans(): void
    {
        $rendered = Template::render(
            "server_name {{ domain }};\nhttp3 {{http3}};\nport {{ php_fpm_port }};",
            ['domain' => 'example.com', 'http3' => true, 'php_fpm_port' => 9101],
        );

        self::assertSame("server_name example.com;\nhttp3 true;\nport 9101;", $rendered);
    }

    public function testRendersFalseAsFalseInsteadOfAnEmptyString(): void
    {
        self::assertSame('http3 false;', Template::render('http3 {{http3}};', ['http3' => false]));
    }

    public function testRejectsAMissingVariableAndNamesTheTemplate(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Missing template variable "root" in "pool.tpl"');

        Template::render('root {{root}};', [], 'pool.tpl');
    }

    public function testRejectsAValueThatIntroducesAnotherPlaceholder(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('still contains unresolved placeholders');

        Template::render('{{domain}}', ['domain' => '{{other}}']);
    }

    public function testLoadsATemplateFromDisk(): void
    {
        $path = sys_get_temp_dir() . '/openhosting-template-' . bin2hex(random_bytes(4)) . '.tpl';
        file_put_contents($path, 'works {{value}}');

        try {
            self::assertSame('works 1', Template::render(Template::load($path), ['value' => 1]));
        } finally {
            @unlink($path);
        }
    }

    public function testRejectsAMissingTemplateFile(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('was not found');

        Template::load('/nonexistent/openhosting/template.tpl');
    }
}
