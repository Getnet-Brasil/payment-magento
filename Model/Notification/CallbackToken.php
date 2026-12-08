<?php
/**
 * Copyright © Getnet. All rights reserved.
 *
 * @author    Bruno Elisei <brunoelisei@o2ti.com>
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace Getnet\PaymentMagento\Model\Notification;

use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Math\Random;

/**
 * Shared secret of the API V2 callback URL.
 *
 * API V2 notifications carry no signature: the merchant registers the callback URL in the Getnet
 * dashboard, so a random token in that URL is what proves the notification comes from Getnet.
 */
class CallbackToken
{
    public const CONFIG_PATH = 'payment/getnet_paymentmagento/notification_token';

    public const PARAM = 'token';

    private const LENGTH = 40;

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @var WriterInterface
     */
    private $configWriter;

    /**
     * @var ReinitableConfigInterface
     */
    private $reinitableConfig;

    /**
     * @var EncryptorInterface
     */
    private $encryptor;

    /**
     * @var Random
     */
    private $mathRandom;

    /**
     * @param ScopeConfigInterface      $scopeConfig
     * @param WriterInterface           $configWriter
     * @param ReinitableConfigInterface $reinitableConfig
     * @param EncryptorInterface        $encryptor
     * @param Random                    $mathRandom
     */
    public function __construct(
        ScopeConfigInterface $scopeConfig,
        WriterInterface $configWriter,
        ReinitableConfigInterface $reinitableConfig,
        EncryptorInterface $encryptor,
        Random $mathRandom
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->configWriter = $configWriter;
        $this->reinitableConfig = $reinitableConfig;
        $this->encryptor = $encryptor;
        $this->mathRandom = $mathRandom;
    }

    /**
     * Token stored for the callback URL (empty when it was never generated).
     *
     * @return string
     */
    public function get(): string
    {
        $stored = (string) $this->scopeConfig->getValue(self::CONFIG_PATH);

        return $stored === '' ? '' : (string) $this->encryptor->decrypt($stored);
    }

    /**
     * Token for the callback URL, generated on first use.
     *
     * @return string
     */
    public function getOrCreate(): string
    {
        $token = $this->get();

        if ($token !== '') {
            return $token;
        }

        $token = $this->mathRandom->getRandomString(self::LENGTH);
        $this->configWriter->save(self::CONFIG_PATH, $this->encryptor->encrypt($token));
        $this->reinitableConfig->reinit();

        return $token;
    }

    /**
     * Check the token received in the callback URL.
     *
     * @param mixed $token
     *
     * @return bool
     */
    public function isValid($token): bool
    {
        $expected = $this->get();

        return $expected !== '' && is_string($token) && hash_equals($expected, $token);
    }
}
