<?php

declare(strict_types=1);

namespace Tests\Unit;

use Jengo\Base\Libraries\FormTypeGenerator;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class FormTypeGeneratorTest extends TestCase
{
    public function testMapsRulesAndDotNotationToTypeScript(): void
    {
        $generator = new FormTypeGenerator();
        $method = new ReflectionMethod($generator, 'rulesToTypeScriptFields');

        $rules = [
            'name'           => 'required|min_length[2]',
            'age'            => 'permit_empty|integer',
            'status'         => 'required|in_list[draft,published]',
            'avatar'         => 'permit_empty|is_image',
            'payload'        => 'permit_empty|valid_json',
            'tags'           => 'permit_empty|is_array',
            'meta.source'    => 'permit_empty|string',
            'items.*.qty'    => 'required|integer',
            'first-name'     => 'required|string',
            'custom_closure' => ['rules' => ['required', static fn () => true]],
        ];

        $lines = $method->invoke($generator, $rules, 1);
        $output = implode("\n", $lines);

        $this->assertStringContainsString('  name: string;', $output);
        $this->assertStringContainsString('  age?: number;', $output);
        $this->assertStringContainsString("  status: 'draft' | 'published';", $output);
        $this->assertStringContainsString('  avatar?: File | null;', $output);
        $this->assertStringContainsString('  payload?: Record<string, unknown>;', $output);
        $this->assertStringContainsString('  tags?: unknown[];', $output);
        $this->assertStringContainsString("  meta?: {\n    source?: string;\n  };", $output);
        $this->assertStringContainsString("  items?: Array<{\n    qty: number;\n  }>;", $output);
        $this->assertStringContainsString("  'first-name': string;", $output);
        $this->assertStringContainsString('  custom_closure: string;', $output);
    }

    public function testBuildInterfaceNameAvoidsModuleCollisions(): void
    {
        $generator = new FormTypeGenerator();
        $method = new ReflectionMethod($generator, 'buildInterfaceName');

        $this->assertSame('PostForm', $method->invoke($generator, 'App', 'PostForm'));
        $this->assertSame('BlogPostForm', $method->invoke($generator, 'Modules\\Blog', 'PostForm'));
        $this->assertSame('AdminBlogPostForm', $method->invoke($generator, 'Modules\\Admin\\Blog', 'PostForm'));
    }
}
