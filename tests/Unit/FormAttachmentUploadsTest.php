<?php

declare(strict_types=1);

namespace Grav\Plugin\Email\Tests\Unit;

use Grav\Plugin\Email\Email;
use Grav\Plugin\Email\Message;
use Grav\Plugin\EmailPlugin;
use PHPUnit\Framework\TestCase;
use RocketTheme\Toolbox\Event\Event;

require_once dirname(__DIR__) . '/Support/grav-stand-ins.php';

/**
 * A form `email` action attaches the files the submission uploaded to the
 * fields named in `attachments`, and nothing else the field's value names.
 */
final class FormAttachmentUploadsTest extends TestCase
{
    /** @var string */
    private $dir;

    /** @var string */
    private $uploaded;

    /** @var string */
    private $other;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/email-attach-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/files', 0777, true);
        $this->uploaded = $this->dir . '/files/upload.png';
        $this->other = $this->dir . '/other.yaml';
        file_put_contents($this->uploaded, 'png');
        file_put_contents($this->other, 'secret: 1');
    }

    protected function tearDown(): void
    {
        @unlink($this->uploaded);
        @unlink($this->other);
        @rmdir($this->dir . '/files');
        @rmdir($this->dir);
    }

    public function testAFileTheSubmissionUploadedIsAttached(): void
    {
        [$plugin, $email] = $this->plugin();
        $form = new AttachFormStandIn(['upload' => [['path' => $this->uploaded]]], ['upload' => [$this->uploaded]]);

        $this->send($plugin, $form, ['upload']);

        $this->assertSame([$this->uploaded], $email->message->attached);
        $this->assertSame(1, $email->sent);
    }

    public function testAPathInTheValueWithNoUploadIsNotAttached(): void
    {
        [$plugin, $email, $grav] = $this->plugin();
        $form = new AttachFormStandIn(['upload' => [['path' => $this->other], ['file' => $this->other]]], []);

        $this->send($plugin, $form, ['upload']);

        $this->assertSame([], $email->message->attached);
        $this->assertCount(2, $grav->warnings);
        // The email itself still goes out.
        $this->assertSame(1, $email->sent);
    }

    public function testOnlyTheUploadedEntryOfAMixedValueIsAttached(): void
    {
        [$plugin, $email] = $this->plugin();
        $form = new AttachFormStandIn(
            ['upload' => [['path' => $this->uploaded], ['path' => $this->dir . '/files/../other.yaml']]],
            ['upload' => [$this->uploaded]]
        );

        $this->send($plugin, $form, ['upload']);

        $this->assertSame([$this->uploaded], $email->message->attached);
    }

    public function testAFileUploadedToAnotherFieldIsNotAttachedFromThisOne(): void
    {
        [$plugin, $email] = $this->plugin();
        $form = new AttachFormStandIn(
            ['upload' => [['path' => $this->uploaded]], 'defaults' => [['path' => $this->other]]],
            ['upload' => [$this->uploaded]]
        );

        $this->send($plugin, $form, ['defaults']);

        $this->assertSame([], $email->message->attached);
    }

    public function testUploadsNotedAtValidationSurviveAnEarlierActionClearingTheFlash(): void
    {
        [$plugin, $email] = $this->plugin();
        $form = new AttachFormStandIn(['upload' => [['path' => $this->uploaded]]], ['upload' => [$this->uploaded]]);

        $plugin->onFormValidationProcessed(new Event(['form' => $form]));
        // An `upload` action, or an earlier `email` action, moves the files and clears the flash.
        $form->flashFiles = [];

        $this->send($plugin, $form, ['upload']);
        $this->assertSame([$this->uploaded], $email->message->attached);

        // A second `email` action in the same process list attaches it as well.
        $this->send($plugin, $form, ['upload']);
        $this->assertSame([$this->uploaded], $email->message->attached);
        $this->assertSame(2, $email->sent);
    }

    /**
     * @return array{0: EmailPlugin, 1: AttachSendingEmail, 2: AttachGravContainer}
     */
    private function plugin(): array
    {
        $grav = new AttachGravContainer();
        $email = new AttachSendingEmail();

        $plugin = (new \ReflectionClass(EmailPlugin::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(EmailPlugin::class, 'grav'))->setValue($plugin, $grav);
        (new \ReflectionProperty(EmailPlugin::class, 'email'))->setValue($plugin, $email);

        return [$plugin, $email, $grav];
    }

    private function send(EmailPlugin $plugin, object $form, array $attachments): void
    {
        $send = new \ReflectionMethod(EmailPlugin::class, 'sendFormEmail');
        $send->invoke($plugin, $form, ['attachments' => $attachments], [], new Event());
    }
}

/** A form with fixed values and a flash holding the given uploads by field. */
final class AttachFormStandIn
{
    /** @var array<string, array> */
    private $values;

    /** @var array<string, string[]> */
    public $flashFiles;

    public function __construct(array $values, array $flashFiles)
    {
        $this->values = $values;
        $this->flashFiles = $flashFiles;
    }

    public function value($name)
    {
        return $this->values[$name] ?? null;
    }

    public function getFlash()
    {
        $files = [];
        foreach ($this->flashFiles as $field => $destinations) {
            foreach ($destinations as $destination) {
                $files[$field][] = new class ($destination) {
                    private $destination;

                    public function __construct(string $destination)
                    {
                        $this->destination = $destination;
                    }

                    public function getDestination()
                    {
                        return $this->destination;
                    }
                };
            }
        }

        return new class ($files) {
            private $files;

            public function __construct(array $files)
            {
                $this->files = $files;
            }

            public function getFilesByFields()
            {
                return $this->files;
            }
        };
    }
}

/** Records what `sendFormEmail()` attached instead of reading the files. */
final class AttachRecordingMessage extends Message
{
    /** @var string[] */
    public $attached = [];

    public function attachFromPath($path): Message
    {
        $this->attached[] = $path;

        return $this;
    }
}

/** An `Email` that builds an empty message and pretends to send it. */
final class AttachSendingEmail extends Email
{
    /** @var AttachRecordingMessage|null */
    public $message;

    /** @var int */
    public $sent = 0;

    public function __construct()
    {
    }

    public function buildMessage(array $params, array $vars = [], bool $templatedAddresses = false): Message
    {
        return $this->message = new AttachRecordingMessage();
    }

    public function send(Message $message, ?\Symfony\Component\Mailer\Envelope $envelope = null): int
    {
        $this->sent++;

        return 1;
    }
}

/** The locator (paths pass through as given), the log and fireEvent(). */
final class AttachGravContainer implements \ArrayAccess
{
    /** @var string[] */
    public $warnings = [];

    /** @var array<string, object> */
    private $services;

    public function __construct()
    {
        $this->services = [
            'locator' => new class {
                public function findResource($uri, $absolute = true, $first = false)
                {
                    return $uri;
                }
            },
            'log' => new class ($this) {
                private $grav;

                public function __construct(AttachGravContainer $grav)
                {
                    $this->grav = $grav;
                }

                public function warning($message): void
                {
                    $this->grav->warnings[] = $message;
                }

                public function error($message): void
                {
                }
            },
        ];
    }

    public function fireEvent($name, $event = null)
    {
        return $event;
    }

    public function offsetExists($offset): bool
    {
        return isset($this->services[$offset]);
    }

    public function offsetGet($offset): mixed
    {
        return $this->services[$offset];
    }

    public function offsetSet($offset, $value): void
    {
        $this->services[$offset] = $value;
    }

    public function offsetUnset($offset): void
    {
        unset($this->services[$offset]);
    }
}
