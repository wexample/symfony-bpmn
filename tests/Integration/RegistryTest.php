<?php

namespace Wexample\SymfonyBpmn\Tests\Integration;

use Wexample\PhpBpmn\Class\Builder\ProcessBuilder;
use Wexample\PhpBpmn\Class\Element\Event;
use Wexample\PhpBpmn\Class\Element\Process;
use Wexample\PhpBpmn\Class\Element\SequenceFlow;
use Wexample\PhpBpmn\Class\Element\Task;
use Wexample\PhpBpmn\Class\Xml\BpmnXmlWriter;
use Wexample\PhpBpmn\Enum\EventPosition;
use Wexample\PhpBpmn\Enum\TaskType;
use Wexample\PhpBpmn\Exception\BpmnParseException;
use Wexample\SymfonyBpmn\Service\BpmnRegistry;
use Wexample\SymfonyBpmn\Service\ProcessCompiler;

/**
 * The registry reading a directory of its own, written by the test.
 */
class RegistryTest extends AbstractBpmnTestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir() . '/bpmn_registry_' . bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory . '/*.bpmn') ?: []);
        rmdir($this->directory);

        parent::tearDown();
    }

    public function testAFileThatCannotBeReadLeavesNoHalfReadRegistryBehind(): void
    {
        $this->writeProcess('a-first.bpmn', 'first_process');
        file_put_contents($this->directory . '/b-broken.bpmn', '<bpmn:definitions');
        $this->writeProcess('c-last.bpmn', 'last_process');

        $registry = new BpmnRegistry(new ProcessCompiler(), [$this->directory]);

        try {
            $registry->all();
            $this->fail('The broken file was read.');
        } catch (BpmnParseException) {
        }

        // Asked again, as the next request of the same worker does: the
        // file is still said broken, the ones read before it are not taken
        // for the whole registry.
        try {
            $registry->has('last_process');
            $this->fail('The files read before the broken one were kept as the registry.');
        } catch (BpmnParseException) {
        }

        // The file repaired, every process is there.
        $this->writeProcess('b-broken.bpmn', 'repaired_process');
        $this->assertSame(['first_process', 'repaired_process', 'last_process'], array_keys($registry->all()));
    }

    public function testAProcessIsNotChargedWithWhatIsWrongInAnotherProcessOfItsFile(): void
    {
        // One file, two processes: a sound one, and one whose task nothing
        // leaves. A data store is drawn beside them, which is said of the
        // file, hence of both.
        $definitions = ProcessBuilder::create('sound_process')
            ->startEvent('sound_asked')
            ->userTask('sound_done')
            ->endEvent('sound_ended')
            ->build();
        $definitions->addUnmodelled('dataStore', 'archive');

        $unfinished = $definitions->addProcess(new Process('unfinished_process'));
        $unfinished->getFlow()->addNode(new Event('unfinished_asked', null, EventPosition::START));
        $unfinished->getFlow()->addNode(new Task('unfinished_done', null, TaskType::USER));
        $unfinished->getFlow()->addFlow(new SequenceFlow('unfinished_flow', 'unfinished_asked', 'unfinished_done'));

        $registry = self::getContainer()->get('test.registry');
        $registry->register($definitions, 'two-processes.bpmn');

        $this->assertSame(['unmodelled_element'], $registry->validate('sound_process')->getCodes());
        $this->assertTrue($registry->validate('sound_process')->isValid());
        $this->assertEqualsCanonicalizing(
            ['unmodelled_element', 'no_end_event', 'no_outgoing_flow'],
            $registry->validate('unfinished_process')->getCodes()
        );
        $this->assertFalse($registry->validate('unfinished_process')->isValid());

        // What a screen lists of each.
        $view = self::getContainer()->get('test.view');
        $this->assertTrue($view->process('sound_process')->getValid());
        $this->assertSame(0, $view->process('sound_process')->getErrorCount());
        $this->assertCount(1, $view->issues('sound_process'));
        $this->assertFalse($view->process('unfinished_process')->getValid());
    }

    private function writeProcess(string $file, string $processId): void
    {
        (new BpmnXmlWriter())->writeFile(
            ProcessBuilder::create($processId)
                ->startEvent($processId . '_asked')
                ->userTask($processId . '_done')
                ->endEvent($processId . '_ended')
                ->build(),
            $this->directory . '/' . $file
        );
    }
}
