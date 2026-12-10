<?php

declare(strict_types=1);

namespace Grav\Plugin\Email\Tests\Unit;

use Grav\Plugin\Email\Message;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Address;

/**
 * to(), cc() and bcc() replace the recipients; addTo(), addCc() and addBcc()
 * keep the ones already there. KahunaCart's owner notifications put every
 * address on a channel on one message this way.
 */
final class AddRecipientsTest extends TestCase
{
    public function testAddToKeepsTheRecipientsAlreadySet(): void
    {
        $message = (new Message())->to('a@example.com');

        self::assertSame($message, $message->addTo('b@example.com'));
        $message->addTo('c@example.com', 'd@example.com');

        self::assertSame(
            ['a@example.com', 'b@example.com', 'c@example.com', 'd@example.com'],
            self::addresses($message->getEmail()->getTo())
        );
    }

    public function testAddCcAndAddBccKeepTheRecipientsAlreadySet(): void
    {
        $message = (new Message())
            ->cc('a@example.com')->addCc('b@example.com')
            ->bcc('c@example.com')->addBcc('d@example.com');

        self::assertSame(['a@example.com', 'b@example.com'], self::addresses($message->getEmail()->getCc()));
        self::assertSame(['c@example.com', 'd@example.com'], self::addresses($message->getEmail()->getBcc()));
    }

    public function testToStillReplacesTheRecipients(): void
    {
        $message = (new Message())->to('a@example.com')->addTo('b@example.com')->to('c@example.com');

        self::assertSame(['c@example.com'], self::addresses($message->getEmail()->getTo()));
    }

    /**
     * @param Address[] $addresses
     * @return string[]
     */
    private static function addresses(array $addresses): array
    {
        return array_map(static function (Address $address): string {
            return $address->getAddress();
        }, $addresses);
    }
}
