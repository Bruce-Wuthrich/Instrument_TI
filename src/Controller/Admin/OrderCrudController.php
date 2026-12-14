<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Order;
use App\Enum\OrderStatus;
use App\I18n\Locales;
use App\Payment\PaymentProvider;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\MoneyField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Commandes : lecture seule (ni création, ni modification, ni suppression).
 *
 * Les changements d'état passent par `OrderTransitionController` (POST + CSRF) et le workflow
 * `order_process` ; ni `paymentReference` ni `paidAt` ne sont modifiables (audit B2).
 *
 * @extends AbstractCrudController<Order>
 */
#[IsGranted('ROLE_ADMIN')]
class OrderCrudController extends AbstractCrudController
{
    public static function getEntityFqcn(): string
    {
        return Order::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Commande')
            ->setEntityLabelInPlural('Commandes')
            ->setDefaultSort(['createdAt' => 'DESC'])
            ->setSearchFields(['customer.email', 'customer.lastName', 'paymentReference']);
    }

    public function configureActions(Actions $actions): Actions
    {
        return $actions
            ->disable(Action::NEW, Action::EDIT, Action::DELETE, Action::BATCH_DELETE)
            ->add(Crud::PAGE_INDEX, Action::DETAIL);
    }

    public function configureFilters(Filters $filters): Filters
    {
        $choices = [];
        foreach (OrderStatus::cases() as $status) {
            $choices[$status->label()] = $status->value;
        }

        return $filters
            ->add(ChoiceFilter::new('status', 'Statut')->setChoices($choices))
            ->add(DateTimeFilter::new('createdAt', 'Date de création'));
    }

    public function configureFields(string $pageName): iterable
    {
        $statusChoices = [];
        foreach (OrderStatus::cases() as $status) {
            $statusChoices[$status->label()] = $status;
        }

        yield TextField::new('id', 'Référence')->onlyOnDetail();
        yield DateTimeField::new('createdAt', 'Créée le');
        yield AssociationField::new('customer', 'Client');
        yield ChoiceField::new('status', 'Statut')
            ->setChoices($statusChoices)
            ->renderAsBadges([
                OrderStatus::Cart->value => 'secondary',
                OrderStatus::PendingPayment->value => 'warning',
                OrderStatus::Paid->value => 'success',
                OrderStatus::Shipped->value => 'info',
                OrderStatus::Cancelled->value => 'danger',
                OrderStatus::Refunded->value => 'dark',
            ]);
        yield TextField::new('locale', 'Langue')
            ->formatValue(static fn (mixed $value): string => Locales::BACK_OFFICE_LABELS[$value] ?? (string) $value);
        yield MoneyField::new('totalInCents', 'Total TTC')->setCurrency('EUR')->setStoredAsCents(true);
        yield DateTimeField::new('paidAt', 'Payée le');
        yield TextField::new('paymentReference', 'Référence de paiement')->onlyOnDetail();
        yield ChoiceField::new('paymentProvider', 'Moyen de paiement')
            ->setChoices(['Banque factice' => PaymentProvider::Fake, 'Stripe' => PaymentProvider::Stripe])
            ->onlyOnDetail();
        yield TextField::new('stripeCheckoutSessionId', 'Session Stripe Checkout')->onlyOnDetail();
        yield TextField::new('refundReference', 'Référence de remboursement')->onlyOnDetail();
        yield DateTimeField::new('updatedAt', 'Modifiée le')->onlyOnDetail();
        yield Field::new('items', 'Articles (copie à l\'achat)')
            ->setTemplatePath('admin/order/_items.html.twig')
            ->onlyOnDetail();
        yield Field::new('shippingAddress', 'Adresse de livraison')
            ->setTemplatePath('admin/order/_address.html.twig')
            ->onlyOnDetail();
        yield Field::new('billingAddress', 'Adresse de facturation')
            ->setTemplatePath('admin/order/_address.html.twig')
            ->onlyOnDetail();
        yield Field::new('transitions', 'Actions')
            ->setVirtual(true)
            ->setTemplatePath('admin/order/_transitions.html.twig')
            ->onlyOnDetail();
    }
}
