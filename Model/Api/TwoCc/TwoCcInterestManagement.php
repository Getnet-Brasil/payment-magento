<?php
/**
 * Copyright © Getnet. All rights reserved.
 *
 * @author    Bruno Elisei <brunoelisei@o2ti.com>
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace Getnet\PaymentMagento\Model\Api\TwoCc;

use Getnet\PaymentMagento\Api\TwoCc\Data\AmountForCalcInterface;
use Getnet\PaymentMagento\Api\TwoCc\Data\IdxInTwoCcInterface;
use Getnet\PaymentMagento\Api\TwoCc\Data\TwoCcInstallmentInterface;
use Getnet\PaymentMagento\Api\TwoCc\TwoCcInterestManagementInterface;
use Getnet\PaymentMagento\Gateway\Config\Config as ConfigBase;
use Getnet\PaymentMagento\Gateway\Config\ConfigCc;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\CartTotalRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface as QuoteCartInterface;

/**
 * Class Two Cc Interest Management - Generate Interest in order.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class TwoCcInterestManagement implements TwoCcInterestManagementInterface
{
    /**
     * Credit Card - Block Name.
     */
    public const CREDIT_CARD = 'CREDIT_CARD';

    /**
     * Rounding tolerance between amounts.
     */
    private const TOLERANCE = 0.01;

    /**
     * @var CartRepositoryInterface
     */
    protected $quoteRepository;

    /**
     * @var CartTotalRepositoryInterface
     */
    protected $quoteTotalRepository;

    /**
     * @var ConfigBase
     */
    protected $configBase;

    /**
     * @var ConsultPSInstallments
     */
    protected $consultInstallments;

    /**
     * @var ConfigCc
     */
    protected $configCc;

    /**
     * ListInstallmentsManagement constructor.
     *
     * @param CartRepositoryInterface      $quoteRepository
     * @param CartTotalRepositoryInterface $quoteTotalRepository
     * @param ConfigBase                   $configBase
     * @param ConfigCc                     $configCc
     */
    public function __construct(
        CartRepositoryInterface $quoteRepository,
        CartTotalRepositoryInterface $quoteTotalRepository,
        ConfigBase $configBase,
        ConfigCc $configCc
    ) {
        $this->quoteRepository = $quoteRepository;
        $this->quoteTotalRepository = $quoteTotalRepository;
        $this->configBase = $configBase;
        $this->configCc = $configCc;
    }

    /**
     * Generate List Installments.
     *
     * @param int                                                             $cartId
     * @param \Getnet\PaymentMagento\Api\TwoCc\Data\AmountForCalcInterface    $amountForCalc
     * @param \Getnet\PaymentMagento\Api\TwoCc\Data\IdxInTwoCcInterface       $idxInTwoCc
     * @param \Getnet\PaymentMagento\Api\TwoCc\Data\TwoCcInstallmentInterface $twoCcInstallment
     *
     * @throws CouldNotSaveException
     * @throws InputException
     * @throws NoSuchEntityException
     *
     * @return array
     */
    public function generateGetnetTwoInterest(
        $cartId,
        AmountForCalcInterface $amountForCalc,
        IdxInTwoCcInterface $idxInTwoCc,
        TwoCcInstallmentInterface $twoCcInstallment
    ) {
        $interest = 0;
        $quote = $this->quoteRepository->getActive($cartId);
        if (!$quote->getItemsCount()) {
            throw new NoSuchEntityException(__('Cart %1 doesn\'t contain products', $cartId));
        }

        $amountInRequest = (float) $amountForCalc->getGetnetAmountForCalc();
        $idxInTwoCc = (int) $idxInTwoCc->getGetnetIdxInTwoCc();
        $installment = (int) $twoCcInstallment->getGetnetTwoCcInstallment();

        $storeId = $quote->getData(QuoteCartInterface::KEY_STORE_ID);

        $amount = $amountInRequest;
        $currentInterest = (float) $quote->getData(TwoCcInstallmentInterface::GETNET_INTEREST_AMOUNT);

        $this->validateRequest($quote, $amountInRequest, $idxInTwoCc, $installment, $currentInterest);

        // No installment selected: the checkout is only clearing the interest, the amount is not priced.
        $interest = $installment
            ? $this->configCc->getCalcInterest($installment, $amount, $storeId)
            : 0.0;

        if ($idxInTwoCc) {
            $interest += $currentInterest;
        }

        $interest = round($interest, 2);

        try {
            $quote->setData(TwoCcInstallmentInterface::GETNET_INTEREST_AMOUNT, $interest);
            $quote->setData(TwoCcInstallmentInterface::BASE_GETNET_INTEREST_AMOUNT, $interest);
            $this->quoteRepository->save($quote);
        } catch (\Exception $e) {
            throw new CouldNotSaveException(__('Unable to save interest.'));
        }

        return $this->quoteTotalRepository->get($cartId);
    }

    /**
     * Reject amounts and installments the checkout could never send.
     *
     * The amount is the share of the order paid by one card: it must be positive and fit in the
     * order total without interest (interest is linear in the amount, so a negative amount would
     * store a discount of the caller's choosing).
     *
     * @param QuoteCartInterface $quote
     * @param float              $amount
     * @param int                $idxInTwoCc
     * @param int                $installment
     * @param float              $currentInterest
     *
     * @throws InputException
     *
     * @return void
     */
    private function validateRequest(
        QuoteCartInterface $quote,
        float $amount,
        int $idxInTwoCc,
        int $installment,
        float $currentInterest
    ): void {
        $storeId = $quote->getData(QuoteCartInterface::KEY_STORE_ID);
        $grandTotal = (float) $quote->getBaseGrandTotal();
        $ceiling = max($grandTotal, $grandTotal - $currentInterest) + self::TOLERANCE;
        $maxInstallment = max(1, (int) $this->configCc->getMaxInstallment($storeId));

        if (!in_array($idxInTwoCc, [0, 1], true) || $installment < 0 || $installment > $maxInstallment) {
            throw new InputException(__('Invalid installment selection.'));
        }

        if ($installment === 0) {
            return;
        }

        if (!is_finite($amount) || $amount <= 0 || $amount > $ceiling) {
            throw new InputException(__('Invalid amount for installment calculation.'));
        }
    }
}
