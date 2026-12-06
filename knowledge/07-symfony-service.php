<?php
/**
 * Architecture Symfony — exemple complet service + injection de dépendances + contrôleur + Doctrine.
 * Fiche technique FR. Symfony 7.4 / PHP 8.2+.
 */
declare(strict_types=1);

namespace App\Service;

use App\Entity\Invoice;
use App\Repository\InvoiceRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

// Service métier avec injection de dépendances par constructeur (autowire).
final class InvoiceService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly InvoiceRepository $invoices,
        private readonly LoggerInterface $logger,
        private readonly string $currency = 'EUR',
    ) {
    }

    public function create(int $customerId, int $amountCents): Invoice
    {
        $invoice = new Invoice();
        $invoice->setCustomerId($customerId);
        $invoice->setAmountCents($amountCents);
        $invoice->setCurrency($this->currency);

        $this->em->persist($invoice);
        $this->em->flush();
        $this->logger->info('Facture créée', ['id' => $invoice->getId()]);

        return $invoice;
    }

    /** @return list<Invoice> */
    public function forCustomer(int $customerId, int $limit = 50): array
    {
        return $this->invoices->findByCustomer($customerId, $limit);
    }
}

// services.yaml :
// services:
//   _defaults: { autowire: true, autoconfigure: true }
//   App\: { resource: '../src/' }
