<?php

declare(strict_types=1);

namespace Payum\Stripe;

use Payum\Core\Model\PaymentMethodType;
use Payum\Core\Result\StoredPaymentMethodDetails;
use Stripe\Customer;
use Stripe\PaymentMethod;
use Stripe\SetupAttempt;
use Stripe\SetupIntent;
use Stripe\StripeObject;
use function is_string;

/**
 * Turns a method Stripe saved into what Payum keeps about it.
 */
final class StripePaymentMethod
{
    /**
     * @param string|null $customer the customer to charge it with, when the method does not name one
     */
    public static function details(PaymentMethod $method, ?string $customer = null): StoredPaymentMethodDetails
    {
        $card = $method->card ?? null;
        $bank = $method->sepa_debit ?? $method->us_bank_account ?? $method->bacs_debit ?? $method->au_becs_debit ?? $method->acss_debit ?? null;

        return StoredPaymentMethodDetails::active(
            $method->id,
            type: self::type($method->type ?? null),
            brand: $card->brand ?? null,
            last4: $card->last4 ?? $bank->last4 ?? null,
            expiryMonth: $card->exp_month ?? null,
            expiryYear: $card->exp_year ?? null,
            gatewayCustomerId: self::customer($method->customer ?? null) ?? $customer,
        );
    }

    /**
     * @param SetupIntent $setup succeeded, with its payment_method and latest_attempt expanded
     */
    public static function fromSetup(SetupIntent $setup): ?StoredPaymentMethodDetails
    {
        $customer = self::customer($setup->customer ?? null);
        $attempt = $setup->latest_attempt ?? null;
        $method = $setup->payment_method ?? null;

        return self::generatedMandate($attempt instanceof SetupAttempt ? ($attempt->payment_method_details ?? null) : null, $customer)
            ?? ($method instanceof PaymentMethod ? self::details($method, $customer) : null);
    }

    /**
     * iDEAL, Bancontact and Sofort cannot be charged again themselves: Stripe saves a SEPA mandate instead.
     */
    public static function generatedMandate(?StripeObject $details, ?string $customer): ?StoredPaymentMethodDetails
    {
        $type = $details->type ?? null;
        $mandate = is_string($type) ? ($details->{$type}->generated_sepa_debit ?? null) : null;

        if (null === $mandate) {
            return null;
        }

        return StoredPaymentMethodDetails::active(
            $mandate instanceof PaymentMethod ? $mandate->id : $mandate,
            type: PaymentMethodType::BankDebit,
            last4: $details->{$type}->iban_last4 ?? null,
            gatewayCustomerId: $customer,
        );
    }

    public static function type(?string $type): PaymentMethodType
    {
        return match ($type) {
            PaymentMethod::TYPE_CARD => PaymentMethodType::Card,
            PaymentMethod::TYPE_SEPA_DEBIT, PaymentMethod::TYPE_US_BANK_ACCOUNT, PaymentMethod::TYPE_BACS_DEBIT, PaymentMethod::TYPE_AU_BECS_DEBIT, PaymentMethod::TYPE_ACSS_DEBIT => PaymentMethodType::BankDebit,
            PaymentMethod::TYPE_PAYPAL, PaymentMethod::TYPE_LINK, PaymentMethod::TYPE_CASHAPP, PaymentMethod::TYPE_AMAZON_PAY, PaymentMethod::TYPE_REVOLUT_PAY => PaymentMethodType::Wallet,
            default => PaymentMethodType::Other,
        };
    }

    private static function customer(Customer|string|null $customer): ?string
    {
        return $customer instanceof Customer ? $customer->id : $customer;
    }
}
