<?php

declare(strict_types=1);

namespace Payum\Core\Tests\Template;

use DOMDocument;
use DOMXPath;
use Nyholm\Psr7\ServerRequest;
use Payum\Core\Model\CreditCard;
use Payum\Core\PayumBuilder;
use Payum\Core\Result\NextAction\RenderTemplate;
use Payum\Core\Template\CardForm;
use Payum\Core\Tests\Mocks\Clock\FrozenClock;
use PHPUnit\Framework\TestCase;
use function json_encode;
use function print_r;
use function serialize;

final class CardFormTest extends TestCase
{
    private const VALID = [
        'holder' => 'Jane Doe',
        'number' => '4242 4242 4242 4242',
        'expiry' => '12/30',
        'cvc' => '987',
    ];

    public function testShouldAskForTheCardFirst(): void
    {
        $form = $this->submit(null);

        $this->assertInstanceOf(RenderTemplate::class, $form);
        $this->assertSame(CardForm::TEMPLATE, $form->template);
        $this->assertSame([], $form->context);
    }

    /**
     * @dataProvider provideCards
     *
     * @param array<string, string> $fields
     */
    public function testShouldTurnWhatWasPostedIntoACard(array $fields, string $number, string $expiry): void
    {
        $card = $this->submit($fields + self::VALID);

        $this->assertInstanceOf(CreditCard::class, $card);
        $this->assertSame('Jane Doe', $card->getHolder());
        $this->assertSame($number, $card->getNumber());
        $this->assertSame($expiry, $card->getExpireAt()->format('Y-m-d'));
        $this->assertStringNotContainsString($number, serialize($card));
        $this->assertStringNotContainsString($number, print_r($card, true));
    }

    /**
     * @return iterable<string, array{array<string, string>, string, string}>
     */
    public static function provideCards(): iterable
    {
        yield 'with spaces' => [[], '4242424242424242', '2030-12-31'];
        yield 'with dashes and a full year' => [[
            'number' => '5555-5555-5555-4444',
            'expiry' => ' 2 / 2028 ',
        ], '5555555555554444', '2028-02-29'];
        yield 'American Express' => [[
            'number' => '378282246310005',
            'cvc' => '1234',
        ], '378282246310005', '2030-12-31'];
        yield 'in its last month' => [[
            'expiry' => '06/26',
        ], '4242424242424242', '2026-06-30'];
    }

    /**
     * @dataProvider provideMistakes
     */
    public function testShouldSayWhatIsWrongWithAField(string $field, mixed $value, string $error): void
    {
        $form = $this->submit([
            $field => $value,
        ] + self::VALID);

        $this->assertInstanceOf(RenderTemplate::class, $form);
        $this->assertSame([
            $field => $error,
        ], $form->context['errors']);
    }

    /**
     * @return iterable<string, array{string, mixed, string}>
     */
    public static function provideMistakes(): iterable
    {
        yield 'no name' => ['holder', ' ', CardForm::REQUIRED];
        yield 'no number' => ['number', '', CardForm::REQUIRED];
        yield 'a number that is a list' => ['number', ['4242424242424242'], CardForm::REQUIRED];
        yield 'a mistyped number' => ['number', '4242424242424241', CardForm::INVALID];
        yield 'a short number' => ['number', '42424242', CardForm::INVALID];
        yield 'letters in the number' => ['number', '4242x4242y4242z4242', CardForm::INVALID];
        yield 'zeros' => ['number', '0000000000000000', CardForm::INVALID];
        yield 'no expiry date' => ['expiry', '', CardForm::REQUIRED];
        yield 'a month that does not exist' => ['expiry', '13/30', CardForm::INVALID];
        yield 'an expiry date with a day' => ['expiry', '2030-12-31', CardForm::INVALID];
        yield 'an expired card' => ['expiry', '05/26', CardForm::EXPIRED];
        yield 'no CVC' => ['cvc', '', CardForm::REQUIRED];
        yield 'a CVC that is too long' => ['cvc', '1234', CardForm::INVALID];
    }

    public function testShouldNotAcceptAThreeDigitCodeForAmericanExpress(): void
    {
        $form = $this->submit([
            'number' => '378282246310005',
        ] + self::VALID);

        $this->assertInstanceOf(RenderTemplate::class, $form);
        $this->assertSame([
            'cvc' => CardForm::INVALID,
        ], $form->context['errors']);
    }

    public function testShouldShowTheMistakesWithoutRepeatingTheNumberOrTheCvc(): void
    {
        $form = $this->submit([
            'holder' => '"><script>alert(1)</script>',
            'number' => '4242424242424241',
        ] + self::VALID);
        $this->assertInstanceOf(RenderTemplate::class, $form);

        foreach ([$html = $this->render($form), serialize($form), (string) json_encode($form), print_r($form, true)] as $output) {
            $this->assertStringNotContainsString('4242424242424241', $output);
            $this->assertStringNotContainsString('987', $output);
        }

        $this->assertStringNotContainsString('<script>alert', $html);

        $page = $this->parse($html);
        $this->assertSame('"><script>alert(1)</script>', $page->evaluate('string(//input[@id="payum-card-holder"]/@value)'));
        $this->assertSame('12/30', $page->evaluate('string(//input[@id="payum-card-expiry"]/@value)'));
        $this->assertSame('', $page->evaluate('string(//input[@id="payum-card-number"]/@value)'));
        $this->assertSame('', $page->evaluate('string(//input[@id="payum-card-cvc"]/@value)'));
        $this->assertSame('true', $page->evaluate('string(//input[@id="payum-card-number"]/@aria-invalid)'));
        $this->assertSame('payum-card-number-error', $page->evaluate('string(//input[@id="payum-card-number"]/@aria-describedby)'));
        $this->assertSame('Check the card number.', $page->evaluate('string(//*[@id="payum-card-number-error"])'));
        $this->assertSame('Check the card number.', $page->evaluate('string(//*[@role="alert"]//a[@href="#payum-card-number"])'));
    }

    public function testShouldLabelEveryField(): void
    {
        $form = $this->submit(null);
        $this->assertInstanceOf(RenderTemplate::class, $form);
        $page = $this->parse($this->render($form));

        foreach ([
            'holder' => 'cc-name',
            'number' => 'cc-number',
            'expiry' => 'cc-exp',
            'cvc' => 'cc-csc',
        ] as $field => $autocomplete) {
            $input = '//input[@name="payum_card[' . $field . ']"]';
            $this->assertSame($autocomplete, $page->evaluate('string(' . $input . '/@autocomplete)'));
            $this->assertNotSame('', $page->evaluate('string(//label[@for=string(' . $input . '/@id)])'));
        }

        $this->assertFalse($page->evaluate('boolean(//*[@role="alert"])'));
    }

    /**
     * @param array<string, mixed>|null $fields
     */
    private function submit(?array $fields): CreditCard | RenderTemplate
    {
        $request = new ServerRequest('POST', 'https://shop.example.com/capture.php');

        return (new CardForm(new FrozenClock('2026-06-30 23:00')))->submit(null === $fields ? $request : $request->withParsedBody([
            CardForm::FIELD => $fields,
        ]));
    }

    private function render(RenderTemplate $form): string
    {
        $server = $_SERVER;
        $_SERVER = [
            'HTTP_HOST' => 'shop.example.com',
        ];

        try {
            return (new PayumBuilder())->addDefaultStorages()->getPayum()->renderer()->render($form->template, $form->context);
        } finally {
            $_SERVER = $server;
        }
    }

    private function parse(string $html): DOMXPath
    {
        $page = new DOMDocument();
        $page->loadHTML($html);

        return new DOMXPath($page);
    }
}
