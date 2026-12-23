<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Services;
use Jengo\Base\Validation\FormHandler;
use Jengo\Base\Validation\ValidatedData;

if (!class_exists(HookFormHandler::class, false)) {
    class HookFormHandler extends FormHandler
    {
        protected array $rules = [
            'name' => 'required|min_length[3]',
        ];

        public bool $beforeCalled = false;
        public bool $transformCalled = false;
        public bool $afterCalled = false;
        public bool $afterValidatedCalled = false;
        public ?bool $afterPassed = null;
        public ?ValidatedData $afterValidatedData = null;

        public function beforeValidation(array $rules = [], array $messages = [], array $options = []): mixed
        {
            $this->beforeCalled = true;
            return null;
        }

        public function transformRules(array $rules = [], array $messages = [], array $options = []): mixed
        {
            $this->transformCalled = true;
            $rules['hooked'] = 'required';
            return $rules;
        }

        public function afterValidation(bool $passed = true, array $errors = [], array $options = []): mixed
        {
            $this->afterCalled = true;
            $this->afterPassed = $passed;
            return null;
        }

        public function afterValidated(mixed $validatedData = null, array $options = []): mixed
        {
            $this->afterValidatedCalled = true;
            $this->afterValidatedData = $validatedData instanceof ValidatedData ? $validatedData : null;
            return null;
        }
    }
}

if (!class_exists(AbortHookFormHandler::class, false)) {
    class AbortHookFormHandler extends FormHandler
    {
        protected array $rules = ['name' => 'required'];

        public function beforeValidation(): mixed
        {
            return false;
        }
    }
}

if (!class_exists(ReplaceDataHookFormHandler::class, false)) {
    class ReplaceDataHookFormHandler extends FormHandler
    {
        protected array $rules = ['name' => 'required'];

        public function afterValidated(mixed $validatedData = null, array $options = []): mixed
        {
            return new ValidatedData(['name' => 'replaced']);
        }
    }
}

if (!class_exists(NoArgHookFormHandler::class, false)) {
    class NoArgHookFormHandler extends FormHandler
    {
        protected array $rules = ['name' => 'required'];

        public bool $beforeCalled = false;
        public bool $transformCalled = false;

        public function beforeValidation(): mixed
        {
            $this->beforeCalled = true;
            return null;
        }

        public function transformRules(array $rules = []): mixed
        {
            $this->transformCalled = true;
            return null; // no change
        }
    }
}

final class FormHandlerHooksTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        helper('Jengo\\Base\\Helpers\\jengo');
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        parent::tearDown();
    }

    private function createRequest(array $data = []): IncomingRequest
    {
        $config = new App();
        $uri = new URI('http://example.com/test');
        $userAgent = new UserAgent();
        $request = new IncomingRequest($config, $uri, 'php://input', $userAgent);

        $_GET = $data;
        $_POST = $data;

        $request->setGlobal('get', $data);
        $request->setGlobal('post', $data);
        $request->setBody(json_encode($data));

        return $request;
    }

    public function testHooksCalledOnSuccess()
    {
        $request = $this->createRequest(['name' => 'Alice', 'hooked' => 'x']);
        $handler = new HookFormHandler($request);

        $this->assertTrue($handler->validate());
        $this->assertTrue($handler->beforeCalled);
        $this->assertTrue($handler->transformCalled);
        $this->assertTrue($handler->afterCalled);
        $this->assertTrue($handler->afterValidatedCalled);
        $this->assertTrue($handler->afterPassed);
        $this->assertNotNull($handler->afterValidatedData);
    }

    public function testTransformRulesAddsField()
    {
        $request = $this->createRequest(['name' => 'Alice']); // missing 'hooked'
        $handler = new HookFormHandler($request);

        $this->assertFalse($handler->validate());
        $this->assertArrayHasKey('hooked', $handler->getErrors());
    }

    public function testBeforeValidationAbort()
    {
        $request = $this->createRequest(['name' => 'Alice']);
        $handler = new AbortHookFormHandler($request);

        $this->assertFalse($handler->validate());
    }

    public function testAfterValidationOnFailure()
    {
        $request = $this->createRequest(['name' => 'Al']); // fails min_length
        $handler = new HookFormHandler($request);

        $this->assertFalse($handler->validate());
        $this->assertTrue($handler->afterCalled);
        $this->assertFalse($handler->afterPassed);
        $this->assertFalse($handler->afterValidatedCalled);
    }

    public function testAfterValidatedReplacesData()
    {
        $request = $this->createRequest(['name' => 'Alice']);
        $handler = new ReplaceDataHookFormHandler($request);

        $this->assertTrue($handler->validate());
        $this->assertSame('replaced', $handler->validated()->any('name'));
    }

    public function testNoArgHooksWork()
    {
        $request = $this->createRequest(['name' => 'Alice']);
        $handler = new NoArgHookFormHandler($request);

        $this->assertTrue($handler->validate());
        $this->assertTrue($handler->beforeCalled);
        $this->assertTrue($handler->transformCalled);
    }

    public function testDefaultHooksAreNoOp()
    {
        $request = $this->createRequest(['name' => 'Alice']);
        $handler = new class ($request) extends FormHandler {
            protected array $rules = ['name' => 'required'];
        };

        $this->assertTrue($handler->validate());
    }
}
