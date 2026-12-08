<?php

declare(strict_types=1);

namespace Jengo\Base\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Jengo\Base\Libraries\FormTypeGenerator;

class TypesCommand extends BaseCommand
{
    protected $group = 'Jengo';
    protected $name = 'jengo:types';
    protected $description = 'Generate TypeScript interfaces from FormHandler classes across App and modules.';
    protected $usage = 'jengo:types';

    public function run(array $params)
    {
        $generator = new FormTypeGenerator();
        $result = $generator->generate();

        CLI::write("Generated {$result['count']} FormHandler interface(s) -> {$result['path']}", 'green');

        foreach ($result['interfaces'] as $name) {
            CLI::write("  • {$name}", 'dark_gray');
        }
    }
}
