<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Events\Events;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Services;
use Jengo\Base\Attributes\Validate;
use Jengo\Base\Validation\FormHandler;
use Jengo\Base\Validation\Step;

if (!class_exists(TestFormHandler::class, false)) {
    class TestFormHandler extends FormHandler
    {
        protected array $rules = [
            'name' => 'required|min_length[3]',
            'email' => 'required|valid_email',
        ];

        protected array $messages = [
            'name' => [
                'required' => 'The name is required.',
            ]
        ];
    }
}

class MultiStepFormHandler extends FormHandler
{
    protected array $rules = [
        'step1_field' => 'required|min_length[3]',
        'step2_field' => 'required|min_length[5]',
        'step3_field' => 'required|numeric',
    ];

    public function stepOne(): Step
    {
        return Step::only(['step1_field']);
    }

    public function stepTwo(): Step
    {
        return Step::only(['step2_field']);
    }

    public function skipStepThree(): Step
    {
        return Step::except(['step3_field']);
    }

    public function badReturn(): string
    {
        return 'not-a-step';
    }

    public function throwingStep(): Step
    {
        throw new \Exception('Step method crashed');
    }
}

class InvalidFormHandler
{
}

class ObfuscatedFormHandler extends FormHandler
{
    protected array $rules = [
        'user_id' => 'required',
    ];
    protected array $obfuscatedFields = ['user_id'];
    protected array $routeParams = [
        'user_id' => 0,
    ];
}

final class FormHandlerTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        helper('Jengo\Base\Helpers\jengo');
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        parent::tearDown();
    }

    private function createRequest(array $data = [], array $headers = []): IncomingRequest
    {
        $config = new App();
        $uri = new URI('http://example.com/test');
        $userAgent = new UserAgent();
        $request = new IncomingRequest($config, $uri, 'php://input', $userAgent);

        foreach ($headers as $key => $val) {
            $request->setHeader($key, $val);
        }

        // Set superglobals
        $_GET = $data;
        $_POST = $data;

        // Set CI4 global request arrays
        $request->setGlobal('get', $data);
        $request->setGlobal('post', $data);

        // Set raw body for JSON requests
        $request->setBody(json_encode($data));

        return $request;
    }

    public function testFormHandlerSuccess()
    {
        $request = $this->createRequest([
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'extra' => 'not-in-rules',
        ]);

        $handler = new TestFormHandler($request);
        $this->assertTrue($handler->validate());
        $this->assertEmpty($handler->getErrors());

        $validated = $handler->validated()->toArray();
        $this->assertArrayHasKey('name', $validated);
        $this->assertArrayHasKey('email', $validated);
        $this->assertArrayNotHasKey('extra', $validated);
    }

    public function testFormHandlerFailure()
    {
        $request = $this->createRequest([
            'name' => 'Al',
            'email' => 'invalid-email',
        ]);

        $handler = new TestFormHandler();
        $this->assertFalse($handler->validate());
        $this->assertNotEmpty($handler->getErrors());
        $this->assertArrayHasKey('name', $handler->getErrors());
        $this->assertArrayHasKey('email', $handler->getErrors());
    }

    public function testFormHelperAndLastInstance()
    {
        $handler = new TestFormHandler();
        FormHandler::setLastInstance($handler);

        $this->assertSame($handler, form());
        $this->assertInstanceOf(TestFormHandler::class, form(TestFormHandler::class));
    }

    public function testValidateAttributeRunsSuccess()
    {
        $request = $this->createRequest([
            'name' => 'Alice',
            'email' => 'alice@example.com',
        ]);

        $attribute = new Validate(TestFormHandler::class);
        $response = $attribute->before($request);

        $this->assertNull($response);
        $this->assertInstanceOf(TestFormHandler::class, form());
        $this->assertSame('Alice', form()->validated()->any('name'));
    }

    public function testValidateAttributeRunsFailureJson()
    {
        $request = $this->createRequest([
            'name' => 'Al',
        ], [
            'Accept' => 'application/json',
        ]);

        $attribute = new Validate(TestFormHandler::class);
        $response = $attribute->before($request);

        $this->assertInstanceOf(ResponseInterface::class, $response);
        $this->assertSame(422, $response->getStatusCode());

        $body = json_decode($response->getBody(), true);
        $this->assertSame('error', $body['status']);
        $this->assertNotEmpty($body['errors']);
    }

    public function testValidateAttributeThrowsOnInvalidHandler()
    {
        $request = $this->createRequest();
        $attribute = new Validate(InvalidFormHandler::class);

        $this->expectException(\RuntimeException::class);
        $attribute->before($request);
    }

    public function testFormHandlerThrowsOnEmptyRules()
    {
        $handler = new class extends FormHandler {};

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('must define validation rules');
        $handler->validate();
    }

    public function testFormHandlerDeobfuscatesValues()
    {
        // Setup sqids hash
        $hash = sqids_hash(12345);

        $request = $this->createRequest([
            'user_id' => $hash,
        ]);

        $handler = new ObfuscatedFormHandler($request);
        $this->assertTrue($handler->validate());
        $this->assertSame(12345, $handler->validated()->any('user_id'));
    }

    public function testValidateAttributeDeobfuscatesRouterParams()
    {
        $hash = sqids_hash(9999);

        $router = Services::router();
        $ref = new \ReflectionClass($router);
        $prop = $ref->getProperty('params');
        $prop->setAccessible(true);
        $prop->setValue($router, [0 => $hash]);

        $request = $this->createRequest();

        $attribute = new Validate(ObfuscatedFormHandler::class);
        $response = $attribute->before($request);

        $this->assertNull($response);
        $this->assertSame(9999, form()->validated()->any('user_id'));
        $this->assertSame(9999, $router->params()[0]);
    }

    public function testFormHandlerGroupsDataBySource()
    {
        // Set distinct request globals
        $_GET = ['id' => 'get-value'];
        $_POST = ['id' => 'post-value'];

        $router = Services::router();
        $ref = new \ReflectionClass($router);
        $prop = $ref->getProperty('params');
        $prop->setAccessible(true);
        $prop->setValue($router, [0 => 'router-value']);

        $request = $this->createRequest();
        $request->setGlobal('get', ['id' => 'get-value']);
        $request->setGlobal('post', ['id' => 'post-value']);

        // Define inline handler
        $handler = new class ($request) extends FormHandler {
            protected array $rules = ['id' => 'required'];
            protected array $routeParams = ['id' => 0];
        };

        $this->assertTrue($handler->validate());

        $validated = $handler->validated();
        $this->assertSame('get-value', $validated->get('id'));
        $this->assertSame('post-value', $validated->post('id'));
        $this->assertSame('router-value', $validated->router('id'));
        $this->assertSame('router-value', $validated->any('id'));
    }

    public function testFormHandlerOverrideFailedResponse()
    {
        // Register event listener
        Events::on('jengo.form.failed', function ($holder) {
            $mockResponse = Services::response()->setBody('overridden-response');
            $holder->setResponse($mockResponse);
        });

        $request = $this->createRequest([
            'name' => 'Al',
        ]);

        $handler = new TestFormHandler($request);
        $this->assertFalse($handler->validate());

        $response = $handler->redirectOrJson($handler->getErrors(), $request);
        $this->assertSame('overridden-response', $response->getBody());

        // Clean up event listener
        Events::removeAllListeners('jengo.form.failed');
    }

    public function testStepOnlyAndExceptRules()
    {
        $baseRules = [
            'name' => 'required',
            'email' => 'required|valid_email',
            'age' => 'permit_empty|numeric',
        ];

        $onlyStep = Step::only(['name', 'email']);
        $this->assertTrue($onlyStep->isOnly());
        $this->assertFalse($onlyStep->isExcept());
        $filtered = $onlyStep->getRules($baseRules);
        $this->assertEquals(['name' => 'required', 'email' => 'required|valid_email'], $filtered);

        $exceptStep = Step::except(['age']);
        $this->assertTrue($exceptStep->isExcept());
        $this->assertFalse($exceptStep->isOnly());
        $filteredExcept = $exceptStep->getRules($baseRules);
        $this->assertEquals(['name' => 'required', 'email' => 'required|valid_email'], $filteredExcept);
    }

    public function testStepInvalidModeThrows()
    {
        $step = new Step('invalid_mode', ['name']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The provided mode for step action is invalid.');
        $step->getRules(['name' => 'required']);
    }

    public function testStepCustomMessagesAndRuleMerges()
    {
        $step = Step::only(['name'], ['name' => 'required|min_length[5]'], ['name' => ['required' => 'Name is custom required']]);
        $rules = $step->getRules(['name' => 'required', 'email' => 'required']);
        $this->assertSame(['name' => 'required|min_length[5]'], $rules);

        $messages = $step->getMessages(['name' => ['required' => 'Old message'], 'email' => ['required' => 'Email required']]);
        $this->assertSame('Name is custom required', $messages['name']['required']);
    }

    public function testFormHandlerValidateWithStepMethod()
    {
        // Provide only step1_field; step2_field and step3_field are missing
        $request = $this->createRequest([
            'step1_field' => 'John',
        ]);

        $handler = new MultiStepFormHandler($request);

        // Validation for stepOne succeeds because only step1_field is required
        $this->assertTrue($handler->validate(['step' => 'stepOne']));
        $this->assertEmpty($handler->getErrors());
        $this->assertSame('John', $handler->validated()->any('step1_field'));
    }

    public function testFormHandlerValidateWithDirectStepInstance()
    {
        $request = $this->createRequest([
            'step2_field' => 'ValidStep2Value',
        ]);

        $handler = new MultiStepFormHandler($request);

        $this->assertTrue($handler->validate(['step' => Step::only(['step2_field'])]));
        $this->assertSame('ValidStep2Value', $handler->validated()->any('step2_field'));
    }

    public function testFormHandlerValidateWithInlineOnlyAndExcept()
    {
        $request = $this->createRequest([
            'step1_field' => 'Alice',
            'step2_field' => 'ValidField2',
        ]);

        $handler = new MultiStepFormHandler($request);

        // Test inline 'only'
        $this->assertTrue($handler->validate(['only' => ['step1_field']]));
        $this->assertSame('Alice', $handler->validated()->any('step1_field'));
        $this->assertNull($handler->validated()->any('step2_field'));

        // Test inline 'except'
        $this->assertTrue($handler->validate(['except' => ['step3_field']]));
        $this->assertSame('Alice', $handler->validated()->any('step1_field'));
        $this->assertSame('ValidField2', $handler->validated()->any('step2_field'));
    }

    public function testValidateAttributeWithOptionsStep()
    {
        $request = $this->createRequest([
            'step1_field' => 'BobBuilder',
        ]);

        // Step one only requires step1_field
        $attribute = new Validate(MultiStepFormHandler::class, options: ['step' => 'stepOne']);
        $response = $attribute->before($request);

        $this->assertNull($response);
        $this->assertInstanceOf(MultiStepFormHandler::class, form());
        $this->assertSame('BobBuilder', form()->validated()->any('step1_field'));
    }

    public function testFormHandlerStepMethodExceptions()
    {
        $request = $this->createRequest();
        $handler = new MultiStepFormHandler($request);

        // Non-existent method
        try {
            $handler->validate(['step' => 'nonExistentStep']);
            $this->fail('Expected InvalidArgumentException was not thrown');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('The step method provided does not exist', $e->getMessage());
        }

        // Method that does not return Step instance
        try {
            $handler->validate(['step' => 'badReturn']);
            $this->fail('Expected RuntimeException was not thrown');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('must return an instance of', $e->getMessage());
        }

        // Method that throws during execution
        try {
            $handler->validate(['step' => 'throwingStep']);
            $this->fail('Expected RuntimeException was not thrown');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('An error occurred while running step method', $e->getMessage());
        }
    }

    public function testFormHandlerFailHelperReturnsResponse()
    {
        $request = $this->createRequest([
            'name' => 'A', // Fails min_length[3]
            'email' => 'invalid-email',
        ], [
            'Accept' => 'application/json',
        ]);

        $handler = new TestFormHandler($request);
        $this->assertFalse($handler->validate());

        $response = $handler->fail();
        $this->assertInstanceOf(ResponseInterface::class, $response);
        $this->assertSame(422, $response->getStatusCode());
    }

    public function testMultiStepAccumulatesValidatedData()
    {
        $request = $this->createRequest([
            'step1_field' => 'Alice',
            'step2_field' => 'SuperSecret',
        ]);

        $handler = new MultiStepFormHandler($request);

        // Step 1
        $this->assertTrue($handler->validate(['step' => 'stepOne']));
        $this->assertSame('Alice', $handler->validated()->any('step1_field'));
        $this->assertNull($handler->validated()->any('step2_field'));

        // Step 2
        $this->assertTrue($handler->validate(['step' => 'stepTwo']));
        // ValidatedData should accumulate both step 1 and step 2
        $this->assertSame('Alice', $handler->validated()->any('step1_field'));
        $this->assertSame('SuperSecret', $handler->validated()->any('step2_field'));

        // Step with 'fresh' => true clears previous validatedData
        $this->assertTrue($handler->validate(['step' => 'stepOne', 'fresh' => true]));
        $this->assertSame('Alice', $handler->validated()->any('step1_field'));
        $this->assertNull($handler->validated()->any('step2_field'));
    }

    public function testDotNotationStepFilteringAndValidatedData()
    {
        $handler = new class extends FormHandler {
            protected array $rules = [
                'user.name' => 'required',
                'user.email' => 'required',
                'profile.bio' => 'permit_empty',
            ];

            public function onlyUser(): Step
            {
                return Step::only(['user']);
            }

            public function onlyName(): Step
            {
                return Step::only(['user.name']);
            }

            public function exceptProfile(): Step
            {
                return Step::except(['profile']);
            }
        };

        $request = $this->createRequest([
            'user' => [
                'name' => 'John Doe',
                'email' => 'john@example.com',
            ],
            'profile' => [
                'bio' => 'Developer',
            ],
        ]);

        $handler = new $handler($request);

        // Filter by parent 'user' - should include all user.* rules
        $this->assertTrue($handler->validate(['step' => 'onlyUser']));
        $this->assertSame('John Doe', $handler->validated()->any('user.name'));
        $this->assertSame('john@example.com', $handler->validated()->any('user.email'));

        // Filter by specific sub-key 'user.name'
        $this->assertTrue($handler->validate(['step' => 'onlyName']));
        $this->assertSame('John Doe', $handler->validated()->any('user.name'));

        // Filter with except 'profile'
        $this->assertTrue($handler->validate(['step' => 'exceptProfile']));
        $this->assertSame('John Doe', $handler->validated()->any('user.name'));
        $this->assertSame('john@example.com', $handler->validated()->any('user.email'));
    }
}
