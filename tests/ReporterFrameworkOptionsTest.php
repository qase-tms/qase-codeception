<?php

declare(strict_types=1);

namespace Tests;

use Codeception\Event\FailEvent;
use Codeception\Event\TestEvent;
use Codeception\Test\Cest;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\IncompleteTestError;
use PHPUnit\Framework\TestCase;
use Qase\Codeception\Attributes\AttributeParser;
use Qase\Codeception\Attributes\AttributeReader;
use Qase\Codeception\Reporter;
use Qase\PhpCommons\Interfaces\ReporterInterface;
use Qase\PhpCommons\Loggers\Logger;
use Qase\PhpCommons\Models\Result;
use ReflectionClass;

class ReporterFrameworkOptionsTest extends TestCase
{
    private array $results = [];
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
    }

    public function testGroupsAreNotTagsByDefault(): void
    {
        $result = $this->runTest($this->reporter(), $this->cest(['api', 'smoke']));

        $this->assertSame(['smoke', 'manual'], $result->tags);
    }

    public function testGroupsBecomeTagsWithoutDuplicates(): void
    {
        $result = $this->runTest($this->reporter(tagsFromGroups: true), $this->cest(['api', 'smoke']));

        $this->assertSame(['smoke', 'manual', 'api'], $result->tags);
    }

    public function testIncompleteTestIsFailedByDefault(): void
    {
        $result = $this->runTest($this->reporter(), $this->cest(), 'incompleteTest', new IncompleteTestError('later'));

        $this->assertSame('failed', $result->execution->getStatus());
    }

    public function testIncompleteTestIsSkippedWhenTheOptionIsOn(): void
    {
        $result = $this->runTest($this->reporter(incompleteAsSkipped: true), $this->cest(), 'incompleteTest', new IncompleteTestError('later'));

        $this->assertSame('skipped', $result->execution->getStatus());
        $this->assertStringContainsString('later', $result->message);
    }

    public function testFailureArtifactsAreAttachedWhenTheOptionIsOn(): void
    {
        $test = $this->cest();
        $png = $this->tempFile('png');
        $html = $this->tempFile('html');
        $test->getMetadata()->addReport('png', $png);
        $test->getMetadata()->addReport('html', $html);
        $test->getMetadata()->addReport('missing', '/no/such/file.png');

        $result = $this->runTest($this->reporter(attachFailureArtifacts: true), $test, 'failTest', new AssertionFailedError('boom'));

        $this->assertSame([$png, $html], array_map(fn($a) => $a->path, $result->attachments));
    }

    public function testFailureArtifactsAreNotAttachedByDefault(): void
    {
        $test = $this->cest();
        $test->getMetadata()->addReport('png', $this->tempFile('png'));

        $result = $this->runTest($this->reporter(), $test, 'failTest', new AssertionFailedError('boom'));

        $this->assertSame([], $result->attachments);
    }

    public function testArtifactsOfAPassedTestAreNotAttached(): void
    {
        $test = $this->cest();
        $test->getMetadata()->addReport('png', $this->tempFile('png'));

        $result = $this->runTest($this->reporter(attachFailureArtifacts: true), $test);

        $this->assertSame([], $result->attachments);
    }

    private function runTest(Reporter $reporter, Cest $test, ?string $failure = null, ?\Throwable $fail = null): Result
    {
        $reporter->startTest(new TestEvent($test));
        if ($failure === null) {
            $reporter->successTest(new TestEvent($test));
        } else {
            $reporter->$failure(new FailEvent($test, $fail, 0.0));
        }
        $reporter->endTest(new TestEvent($test));

        return end($this->results);
    }

    private function reporter(bool $tagsFromGroups = false, bool $incompleteAsSkipped = false, bool $attachFailureArtifacts = false): Reporter
    {
        // Extension::__construct and _initialize read the suite and Qase config; the options are set directly instead
        $class = new ReflectionClass(Reporter::class);
        $reporter = $class->newInstanceWithoutConstructor();
        $results = &$this->results;
        $values = [
            'reporter' => new class ($results) implements ReporterInterface {
                private array $results;

                public function __construct(array &$results)
                {
                    $this->results = &$results;
                }

                public function startRun(): void {}

                public function completeRun(): void {}

                public function sendResults(): void {}

                public function addResult(Result $result): void
                {
                    $this->results[] = $result;
                }
            },
            'attributeParser' => new AttributeParser(new Logger(), new AttributeReader()),
            'tagsFromGroups' => $tagsFromGroups,
            'incompleteAsSkipped' => $incompleteAsSkipped,
            'attachFailureArtifacts' => $attachFailureArtifacts,
        ];
        foreach ($values as $name => $value) {
            $property = $class->getProperty($name);
            $property->setValue($reporter, $value);
        }

        return $reporter;
    }

    private function cest(array $groups = []): Cest
    {
        $test = new Cest(new OptionsFixtureCest(), 'tagged', __FILE__);
        $test->getMetadata()->setGroups($groups);

        return $test;
    }

    private function tempFile(string $extension): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('qase_codecept_', true) . '.' . $extension;
        file_put_contents($path, 'x');
        $this->tempFiles[] = $path;

        return $path;
    }
}

class OptionsFixtureCest
{
    #[\Qase\Codeception\Attributes\Tags('smoke', 'manual')]
    public function tagged(): void {}
}
