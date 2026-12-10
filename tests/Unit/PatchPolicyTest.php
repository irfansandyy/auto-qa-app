<?php

namespace Tests\Unit;

use App\Services\PatchPolicy;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PatchPolicyTest extends TestCase
{
    private const APPLICATION = 'app/Http/Controllers/RegistrationController.php';

    private const REGRESSION = 'tests/Feature/RegistrationRegressionTest.php';

    public function test_accepts_an_existing_application_change_and_returns_the_new_regression_path(): void
    {
        $files = [self::APPLICATION => '<?php // repaired', self::REGRESSION => '<?php // new regression'];

        $test = (new PatchPolicy)->validate($files, [self::APPLICATION => 'original']);

        $this->assertSame(self::REGRESSION, $test);
    }

    public function test_accepts_directly_served_first_party_assets_with_a_new_regression_test(): void
    {
        $asset = 'public/dashboard.js';

        $test = (new PatchPolicy)->validate([$asset => 'repaired', self::REGRESSION => '<?php // new regression'], [$asset => 'original']);

        $this->assertSame(self::REGRESSION, $test);
    }

    public function test_accepts_config_dependency_manifests_new_files_and_multi_file_patches_up_to_40_files(): void
    {
        $files = [
            self::APPLICATION => '<?php // repaired',
            'app/Http/Middleware/SecurityHeaders.php' => '<?php // new middleware',
            'bootstrap/app.php' => '<?php // register middleware',
            'config/app.php' => '<?php // config update',
            'composer.json' => '{"require":{"laravel/framework":"^12.0"}}',
            'composer.lock' => str_repeat(' ', 80_000),
            'package.json' => '{"dependencies":{}}',
            self::REGRESSION => '<?php // new regression',
        ];

        $test = (new PatchPolicy)->validate($files, [self::APPLICATION => 'original', 'composer.json' => 'old']);

        $this->assertSame(self::REGRESSION, $test);
    }

    #[DataProvider('unsafeRepairs')]
    public function test_rejects_repairs_outside_the_bounded_application_and_new_regression_scope(array $files, array $original): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new PatchPolicy)->validate($files, $original);
    }

    public static function unsafeRepairs(): array
    {
        $source = self::APPLICATION;
        $test = self::REGRESSION;
        $original = [$source => 'original', 'tests/Feature/ExistingTest.php' => 'original'];
        $tooMany = [];
        for ($i = 1; $i <= 41; $i++) {
            $tooMany["app/File{$i}.php"] = '<?php // file';
        }
        $tooMany[$test] = 'regression';

        return [
            'empty patch' => [[], $original],
            'source without a regression' => [[$source => 'fixed'], $original],
            'regression without an application change' => [[$test => 'regression'], $original],
            'path traversal' => [[$source => 'fixed', 'tests/Feature/../../secret.php' => 'regression'], $original],
            'env file mutation' => [['.env' => 'APP_KEY=bad', $test => 'regression'], $original],
            'generated public asset' => [['public/build/app.js' => 'fixed', $test => 'regression'], ['public/build/app.js' => 'original']],
            'public PHP endpoint' => [['public/index.php' => 'fixed', $test => 'regression'], ['public/index.php' => 'original']],
            'workflow mutation' => [['.github/workflows/ci.yml' => 'fixed', $test => 'regression'], $original],
            'existing test replacement' => [[$source => 'fixed', 'tests/Feature/ExistingTest.php' => 'regression'], $original],
            'multiple new tests' => [[$source => 'fixed', $test => 'first', 'tests/Feature/AnotherTest.php' => 'second'], $original],
            'new test without Test suffix' => [[$source => 'fixed', 'tests/Feature/registration.php' => 'regression'], $original],
            'patch above 3 MB' => [[
                $source => str_repeat('x', 500_000),
                'app/A.php' => str_repeat('x', 500_000),
                'app/B.php' => str_repeat('x', 500_000),
                'app/C.php' => str_repeat('x', 500_000),
                'app/D.php' => str_repeat('x', 500_000),
                'app/E.php' => str_repeat('x', 500_000),
                'app/F.php' => str_repeat('x', 500_000),
                $test => 'regression',
            ], $original],
            'too many files' => [$tooMany, $original],
            'non-string file contents' => [[$source => ['code'], $test => 'regression'], $original],
            'double slash path' => [[$source => 'fixed', 'tests/Feature//RegistrationTest.php' => 'regression'], $original],
        ];
    }
}
