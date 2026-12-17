<?php

namespace Webkul\Stripe\Payment;

use Illuminate\Support\Facades\Storage;
use Webkul\Payment\Payment\Payment;

class Stripe extends Payment
{
    /**
     * Payment method code
     *
     * @var string
     */
    protected $code = 'stripe';

    public function getRedirectUrl(): string
    {
        return route('stripe.process');
    }

    /**
     * Check if payment method is available.
     */
    public function isAvailable(): bool
    {
        return parent::isAvailable() && $this->hasValidCredentials();
    }

    /**
     * Get Stripe secret API key.
     */
    public function getApiKey(): ?string
    {
        return $this->getConfigData('stripe_api_key');
    }

    /**
     * Validate Stripe credentials.
     */
    public function hasValidCredentials(): bool
    {
        return ! empty($this->getApiKey());
    }

    /**
     * Returns payment method image.
     */
    public function getImage(): string
    {
        $url = $this->getConfigData('image');

        return $url ? Storage::url($url) : asset('vendor/stripe/images/stripe.svg');
    }
}
