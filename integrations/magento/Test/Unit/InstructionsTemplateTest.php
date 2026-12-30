<?php

declare(strict_types=1);

namespace Suawave\Payment\Test\Unit;

use Suawave\Payment\Block\Info\Suawave as InfoBlock;
use Suawave\Payment\Block\Payment\Instructions;
use Suawave\Payment\Core\Decimal;
use Suawave\Payment\Core\ExpectedPayment;
use Suawave\Payment\Core\GatewayClient;
use Suawave\Payment\Core\PaymentAttempts;
use Suawave\Payment\Model\Config;
use Suawave\Payment\Model\DeadlineFormatter;
use Suawave\Payment\Model\ExpiryNoter;
use Suawave\Payment\Model\OrderResolver;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\View\Element\Template\Context;
use PHPUnit\Framework\TestCase;

final class InstructionsTemplateTest extends TestCase
{
    private const QR = 'data:image/png;base64,QUJD';
    private const TEMPLATE = 'Suawave_Payment::payment/instructions.phtml';

    private AttemptHarness $shop;
    private Context $context;
    private DeadlineFormatter $formatter;
    private ?ScriptedGateway $qrGateway = null;

    protected function setUp(): void
    {
        $this->shop = new AttemptHarness();
        $request = new class implements RequestInterface {
            public array $params = [];

            public function getParam($key, $defaultValue = null)
            {
                return $this->params[$key] ?? $defaultValue;
            }
        };
        $this->context = new Context($request, 'https://shop.example', dirname(__DIR__, 2));
        $this->formatter = new DeadlineFormatter(new class implements TimezoneInterface {
            public function getConfigTimezone($scopeType = null, $scopeCode = null)
            {
                return 'UTC';
            }

            public function formatDateTime($date, $dateType = \IntlDateFormatter::SHORT, $timeType = \IntlDateFormatter::SHORT, $locale = null, $timezone = null, $pattern = null)
            {
                return $date->setTimezone(new \DateTimeZone((string) $timezone))->format('Y-m-d H:i');
            }
        });
    }

    public function testOpenWindowShowsAddressQrAndDeadline(): void
    {
        $deadline = $this->deadlineIn(3600);
        $html = $this->renderInstructions();
        self::assertStringContainsString(AttemptHarness::OLD_ADDRESS, $html);
        self::assertStringContainsString(self::QR, $html);
        self::assertStringContainsString(gmdate('Y-m-d H:i', $deadline) . ' (UTC)', $html);
        self::assertStringNotContainsString('suawave/payment/renew', $html);
        self::assertSame([
            'Coin' => 'USDT on TRON (TRC20)',
            'Amount' => '25.00 USDT',
            'Deposit address' => AttemptHarness::OLD_ADDRESS,
            'Pay before' => gmdate('Y-m-d H:i', $deadline) . ' (UTC)',
        ], $this->infoLines());
    }

    public function testLapsedConfirmationShowsTheClosedMessageAndAddsOneAdminNote(): void
    {
        $this->deadlineIn(-86401);
        self::assertTrue($this->shop->confirm(AttemptHarness::OLD_NONCE, AttemptHarness::OLD_ADDRESS, 'detected', pending: '1')->isAcknowledged());

        $html = $this->renderInstructions();
        self::assertStringContainsString('Payment window closed', $html);
        self::assertStringContainsString('Get a new payment address', $html);
        self::assertStringNotContainsString('confirming on', $html);
        $this->renderInstructions();
        self::assertSame(1, $this->shop->notesContaining('transfer detected but never confirmed — check before shipping or cancelling'));
    }

    public function testVerifiedDetectionHidesPaymentDetailsUntilTheDepositIsConfirmed(): void
    {
        $this->deadlineIn(-1);
        $nonce = (string) $this->shop->info(ExpectedPayment::NONCE);
        $address = AttemptHarness::OLD_ADDRESS;
        self::assertTrue($this->shop->confirm($nonce, $address, 'detected', '15.000000', '1', 'same-tx')->isAcknowledged());
        self::assertTrue($this->shop->confirm($nonce, $address, 'detected-retry', '15.000000', '1', 'same-tx')->isAcknowledged());

        $html = $this->renderInstructions();
        self::assertSame('0', $this->shop->info(ExpectedPayment::RECEIVED));
        self::assertSame(1, $this->shop->notesContaining('waiting for network confirmation'));
        self::assertStringContainsString('confirming on TRON, usually about 1 minute', $html);
        self::assertStringContainsString('payment-status', $html);
        self::assertStringNotContainsString($address, $html);
        self::assertStringNotContainsString(self::QR, $html);
        self::assertStringNotContainsString('Get a new payment address', $html);
        self::assertSame(['Payment' => 'Payment received — confirming on TRON, usually about 1 minute.'], $this->infoLines());

        self::assertTrue($this->shop->confirm($nonce, $address, 'confirmed', '15.000000', '0', 'same-tx')->isAcknowledged());
        self::assertTrue($this->shop->confirm($nonce, $address, 'confirmed', '15.000000', '0', 'same-tx')->isAcknowledged());
        self::assertTrue($this->shop->confirm($nonce, $address, 'detected-late', '15.000000', '1', 'same-tx')->isAcknowledged());
        self::assertSame('15.000000', $this->shop->info(ExpectedPayment::RECEIVED));
        self::assertStringContainsString('Payment window closed', $this->renderInstructions());

        self::assertTrue($this->shop->confirm($nonce, $address, 'confirmed-rest', '10.000000')->isAcknowledged());
        self::assertSame('1', $this->shop->info(ExpectedPayment::PAID));
        self::assertStringContainsString('No further transfer is needed', $this->renderInstructions());
    }

    public function testPartlyPaidOrderShowsWhatIsStillToPayInThePaymentInformation(): void
    {
        $this->deadlineIn(3600);
        $this->shop->order->payment->info[ExpectedPayment::RECEIVED] = '10.000000';
        $lines = $this->infoLines();
        self::assertSame('10.00 USDT', $lines['Received so far']);
        self::assertSame('15.00 USDT', $lines['Still to pay']);
        self::assertSame(AttemptHarness::OLD_ADDRESS, $lines['Deposit address']);
    }

    public function testCoveredOrderHidesTheAddressInThePaymentInformation(): void
    {
        $this->deadlineIn(3600);
        $this->shop->order->payment->info[ExpectedPayment::RECEIVED] = '25.000000';
        $lines = $this->infoLines();
        self::assertSame('Amount received, awaiting confirmation', $lines['Payment']);
        self::assertArrayNotHasKey('Deposit address', $lines);
    }

    public function testPaymentInformationTemplateShowsTheLogoAndTheLines(): void
    {
        $this->deadlineIn(3600);
        $block = new InfoBlock($this->context, $this->formatter, ['info' => $this->shop->order->payment]);
        $block->setTemplate('Suawave_Payment::info/suawave.phtml');
        $html = $block->toHtml();
        self::assertStringContainsString('static/Suawave_Payment/images/suawave-logo.png', $html);
        self::assertStringContainsString(AttemptHarness::OLD_ADDRESS, $html);
        self::assertStringContainsString('USDT on TRON (TRC20)', $html);
        self::assertFileExists(dirname(__DIR__, 2) . '/view/base/web/images/suawave-logo.png');
    }

    public function testTestModeOrderShowsTheTestModeLineInThePaymentInformation(): void
    {
        $deadline = $this->deadlineIn(3600);
        $this->shop->order->payment->setAdditionalInformation(Config::TEST_MODE_INFO_KEY, '1');
        $lines = $this->infoLines();
        self::assertSame(gmdate('Y-m-d H:i', $deadline) . ' (UTC)', $lines['Pay before']);
        self::assertSame('Suawave test mode, no real funds', $lines['Mode']);
    }

    public function testExpiredUnpaidAttemptShowsTheClosedWindowWithTheOrderIdAndARenewForm(): void
    {
        $this->deadlineIn(-60);
        $html = $this->renderInstructions();
        self::assertStringNotContainsString(AttemptHarness::OLD_ADDRESS, $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString(self::QR, $html);
        self::assertNull($this->qrGateway);
        self::assertStringContainsString('Payment window closed', $html);
        self::assertStringContainsString('order ' . $this->shop->order->incrementId, $html);
        self::assertStringContainsString('action="https://shop.example/suawave/payment/renew"', $html);
        self::assertStringContainsString('name="form_key"', $html);
        self::assertSame(1, $this->shop->notesContaining('Suawave payment window closed'));
        $this->renderInstructions();
        self::assertSame(1, $this->shop->notesContaining('Suawave payment window closed'));
        $lines = $this->infoLines();
        self::assertSame($this->shop->order->incrementId, $lines['Order']);
        self::assertArrayHasKey('Payment window closed on', $lines);
        self::assertStringNotContainsString(AttemptHarness::OLD_ADDRESS, implode(' ', $lines));
    }

    public function testPaidAttemptNeverShowsTheAddressAgainAfterExpiry(): void
    {
        self::assertTrue($this->shop->confirm(AttemptHarness::OLD_NONCE, AttemptHarness::OLD_ADDRESS, 'paid-1')->isAcknowledged());
        foreach ([3600, -86400] as $offset) {
            $this->deadlineIn($offset);
            $html = $this->renderInstructions();
            self::assertStringNotContainsString(AttemptHarness::OLD_ADDRESS, $html);
            self::assertStringNotContainsString('<img', $html);
            self::assertStringContainsString('Payment received', $html);
            self::assertStringContainsString('order ' . $this->shop->order->incrementId, $html);
            self::assertStringNotContainsString('suawave/payment/renew', $html);
            self::assertSame(['Payment' => 'Received'], $this->infoLines());
        }
        self::assertNull($this->qrGateway);
        self::assertSame(0, $this->shop->notesContaining('Suawave payment window closed'));
    }

    public function testRenewedAttemptShowsOnlyTheNewAddress(): void
    {
        $this->deadlineIn(-60);
        self::assertSame(PaymentAttempts::RENEWED, $this->shop->renew(time()));
        $this->shop->order->payment->info[ExpectedPayment::EXPIRES_AT] = (string) (time() + 3600);
        $html = $this->renderInstructions();
        self::assertStringContainsString(AttemptHarness::NEW_ADDRESS, $html);
        self::assertStringNotContainsString(AttemptHarness::OLD_ADDRESS, $html);
    }

    public function testRenewalCommentSaysAConfirmedOldDepositStillPaysAnUnpaidOrder(): void
    {
        $this->deadlineIn(-60);
        $this->shop->renew(time());
        self::assertSame(1, $this->shop->notesContaining('still recorded and pays this order while it is unpaid'));
        self::assertSame(0, $this->shop->notesContaining('never change the order status'));
    }

    public function testCustomerOrderPageOnlyResolvesTheLoggedInOwnersOrder(): void
    {
        $this->deadlineIn(-60);
        $this->context->getRequest()->params['order_id'] = '1';
        self::assertSame('', $this->renderInstructions());
        $this->shop->order->customerId = 9;
        self::assertSame('', $this->renderInstructions(8));
        $html = $this->renderInstructions(9);
        self::assertStringContainsString('name="order_id" value="1"', $html);
    }

    public function testPartialPaymentsAndCoveredAmountUseSafeInstructionsAndMatchingQr(): void
    {
        $this->deadlineIn(3600);
        $info = &$this->shop->order->payment->info;
        $info[ExpectedPayment::EXPECTED] = '25.000000000000000001';
        $info[ExpectedPayment::MINIMUM] = '10.000000000000000001';
        foreach (['10' => '15.000001', '20' => '10.000001'] as $received => $shown) {
            $info[ExpectedPayment::RECEIVED] = (string) $received;
            $html = $this->renderInstructions();
            if ($received !== 20) {
                self::assertStringContainsString('Still to pay', $html);
            }
            self::assertStringContainsString($shown, $html);
            parse_str((string) parse_url($this->qrGateway->urls[0], PHP_URL_QUERY), $query);
            self::assertSame($shown, $query['value']);
            if ($received === 20) {
                self::assertStringContainsString('5.000001 TRC20/USDT is still missing, but a transfer below 10.000001 TRC20/USDT is not added to your order. Contact the shop, or send at least:', $html);
            }
        }
        $info[ExpectedPayment::RECEIVED] = '26';
        $html = $this->renderInstructions();
        self::assertStringContainsString('Do not send more funds.', $html);
        self::assertStringNotContainsString((string) $info[ExpectedPayment::ADDRESS], $html);
        self::assertStringNotContainsString('<img', $html);
        $info[ExpectedPayment::RECEIVED] = '10';
        unset($info[ExpectedPayment::MINIMUM]);
        $html = $this->renderInstructions();
        self::assertStringContainsString('minimum per transfer is unavailable', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('Send exactly', $html);
    }

    private function deadlineIn(int $seconds): int
    {
        $deadline = time() + $seconds;
        $this->shop->order->payment->info[ExpectedPayment::EXPIRES_AT] = (string) $deadline;
        return $deadline;
    }

    private function renderInstructions(int $customerId = 0): string
    {
        $checkout = new CheckoutSession();
        $checkout->lastRealOrder = $this->shop->order;
        $customer = new CustomerSession();
        $customer->customerId = $customerId;
        $orders = new class ($this->shop) implements \Magento\Sales\Api\OrderRepositoryInterface {
            public function __construct(private AttemptHarness $shop)
            {
            }

            public function save($order)
            {
                return $this->shop->repository->save($order);
            }

            public function get($id)
            {
                if ((int) $id !== (int) $this->shop->order->id) {
                    throw new \Magento\Framework\Exception\NoSuchEntityException('missing');
                }
                return $this->shop->order;
            }
        };
        $block = new Instructions(
            $this->context,
            new OrderResolver($checkout, $customer, $orders),
            $this->config(),
            $this->formatter,
            new ExpiryNoter(new PaymentAttempts($this->shop->ledger, $this->shop->transaction), $this->formatter),
            ['template' => self::TEMPLATE]
        );
        return $block->toHtml();
    }

    public function testInfoBlockShowsTheTitleOnceAndFormatsBscAmounts(): void
    {
        $this->deadlineIn(300);
        $block = new InfoBlock($this->context, $this->formatter, ['info' => $this->shop->order->payment]);
        $html = $block->toHtml();
        self::assertSame(1, substr_count($html, 'Pay with Suawave'));
        self::assertStringContainsString('Pay before', $html);
    }

    public function testBscAmountsRoundUpToSixDecimalsWithoutTrailingZerosAndKeepTwoForPlainAmounts(): void
    {
        self::assertSame('12.011261', Decimal::display('12.011260345365980608', 6));
        self::assertSame('12.011184', Decimal::display('12.011183118544993788', 6));
        self::assertSame('12.011819', Decimal::display('12.011818063280722264', 6));
        self::assertSame('12.011183', Decimal::display('12.011183000000000000', 6));
        self::assertSame('10.00', Decimal::display('10.000000000000000000', 6));
        self::assertSame('10.000001', Decimal::display('10.000000000000000001', 6));
        self::assertSame('13.00', Decimal::display('12.9999999', 6));
        self::assertSame('25.00', Decimal::display('25.00', 6));
        self::assertSame('0.000002', Decimal::display('0.0000010004', 6));
        self::assertSame('25', Decimal::display('25', 6));
        self::assertSame(6, Decimal::displayPlaces('bep20/usdt'));
        self::assertNull(Decimal::displayPlaces('eth/eth'));
        self::assertSame('12.00', Decimal::plain('12.000000000000000000'));
        self::assertSame('12.011183118544993788', Decimal::plain('12.011183118544993788'));
    }

    public function testDisplayedAmountIsNeverBelowTheStoredAmount(): void
    {
        for ($i = 0; $i < 500; $i++) {
            $stored = random_int(10, 99) . '.' . str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT) . str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
            $shown = Decimal::display($stored, 6);
            self::assertLessThanOrEqual(6, strlen($shown) - strpos($shown, '.') - 1, $stored);
            self::assertTrue(Decimal::atLeast($shown, $stored), $stored);
            self::assertSame(-1, bccomp(bcsub($shown, $stored, 18), '0.000001', 18), $stored);
        }
    }

    public function testShownAmountAndQrRoundUpSoPayingTheShownAmountPaysTheOrder(): void
    {
        $this->shop->order->payment->info[ExpectedPayment::EXPECTED] = '12.011183118544993788';
        $this->deadlineIn(3600);
        $html = $this->renderInstructions();
        self::assertStringContainsString('<strong>12.011184 TRC20/USDT</strong>', $html);
        self::assertStringNotContainsString('12.011183', $html);
        self::assertNotNull($this->qrGateway);
        self::assertStringContainsString('value=12.011184&', $this->qrGateway->urls[0]);
        self::assertTrue($this->shop->confirm(AttemptHarness::OLD_NONCE, AttemptHarness::OLD_ADDRESS, 'short-1', '12.011183')->isAcknowledged());
        self::assertSame('0', (string) ($this->shop->info(ExpectedPayment::PAID) ?? '0'));
        self::assertSame(1, $this->shop->notesContaining('Received on that address in total: 12.011183.'));
    }

    public function testPayingTheShownAmountMarksTheOrderPaidAndTheStoredAmountStaysExact(): void
    {
        $this->shop->order->payment->info[ExpectedPayment::EXPECTED] = '12.011183118544993788';
        $this->deadlineIn(3600);
        $this->renderInstructions();
        self::assertTrue($this->shop->confirm(AttemptHarness::OLD_NONCE, AttemptHarness::OLD_ADDRESS, 'shown-1', '12.011184')->isAcknowledged());
        self::assertSame('1', $this->shop->info(ExpectedPayment::PAID));
        self::assertSame('12.011183118544993788', $this->shop->info(ExpectedPayment::EXPECTED));
    }

    public function testOrderCommentsShowDepositsWithoutTrailingZeros(): void
    {
        self::assertTrue($this->shop->confirm(AttemptHarness::OLD_NONCE, AttemptHarness::OLD_ADDRESS, 'bsc-1', '25.000000000000000000')->isAcknowledged());
        self::assertSame(1, $this->shop->notesContaining(' of 25.00 on TRON (event bsc-1)'));
        self::assertSame(1, $this->shop->notesContaining('Received on that address in total: 25.00.'));
        self::assertSame(0, $this->shop->notesContaining('25.000000'));
    }

    private function infoLines(): array
    {
        $block = new InfoBlock($this->context, $this->formatter, ['info' => $this->shop->order->payment]);
        return $block->getSpecificInformation();
    }

    private function config(): Config
    {
        $scope = new class implements ScopeConfigInterface {
            public function getValue($path, $scopeType = 'default', $scopeCode = null)
            {
                return '';
            }
        };
        return new class ($scope, $this) extends Config {
            public function __construct(ScopeConfigInterface $scope, private InstructionsTemplateTest $test)
            {
                parent::__construct($scope, new StoreStub());
            }

            public function client(?int $storeId = null): GatewayClient
            {
                return $this->test->qrClient();
            }
        };
    }

    public function qrClient(): GatewayClient
    {
        $this->qrGateway = new ScriptedGateway([['status' => 'success', 'qr_code' => self::QR]]);
        return new GatewayClient('https://gw.example', $this->qrGateway);
    }
}
