<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Entity\Category;
use App\Entity\Product;
use App\Entity\ProductImage;
use App\Form\Admin\ProductImageType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormFactoryInterface;

/** `ProductImageType` : entrée de la collection d'images du formulaire produit. */
final class ProductImageTypeTest extends KernelTestCase
{
    /** @return \Symfony\Component\Form\FormInterface<Product> */
    private function formulaireProduit(Product $produit): \Symfony\Component\Form\FormInterface
    {
        return self::getContainer()->get(FormFactoryInterface::class)
            ->createBuilder(FormType::class, $produit, ['data_class' => Product::class, 'csrf_protection' => false])
            ->add('images', CollectionType::class, [
                'entry_type' => ProductImageType::class,
                'allow_add' => true,
                'allow_delete' => true,
                'by_reference' => false,
            ])
            ->getForm();
    }

    private function produit(): Product
    {
        return new Product('Violon', 'Description', 10_000, new Category('Cordes', 'cordes'), 1);
    }

    public function testUneEntreeAjouteeEstRattacheeAuProduitParent(): void
    {
        $produit = $this->produit();
        $form = $this->formulaireProduit($produit);

        $form->submit(['images' => [0 => ['altText' => 'Vue de face', 'position' => '3']]]);

        self::assertTrue($form->isSynchronized(), 'Le formulaire doit être synchronisé.');
        self::assertCount(1, $produit->getImages());
        /** @var ProductImage $image */
        $image = $produit->getImages()->first();
        self::assertSame($produit, $image->getProduct(), 'L\'image doit pointer vers le produit parent.');
        self::assertSame('Vue de face', $image->getAltText());
        self::assertSame(3, $image->getPosition());
    }

    public function testPlusieursEntreesAvecPositions(): void
    {
        $produit = $this->produit();
        $form = $this->formulaireProduit($produit);

        $form->submit(['images' => [
            0 => ['altText' => 'a', 'position' => '0'],
            1 => ['altText' => 'b', 'position' => '1'],
        ]]);

        self::assertCount(2, $produit->getImages());
        self::assertSame([0, 1], array_map(static fn (ProductImage $i): int => $i->getPosition(), $produit->getImages()->toArray()));
    }

    public function testPositionVideRevientAZero(): void
    {
        $produit = $this->produit();
        $form = $this->formulaireProduit($produit);

        $form->submit(['images' => [0 => ['altText' => '', 'position' => '']]]);

        self::assertSame(0, $produit->getImages()->first()->getPosition());
    }

    public function testHorsDuFormulaireDUnProduitUneLogicExceptionEstLevee(): void
    {
        $form = self::getContainer()->get(FormFactoryInterface::class)->create(ProductImageType::class, null, ['csrf_protection' => false]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('doit être imbriqué');

        $form->submit(['altText' => 'x', 'position' => '1']);
    }

    public function testLesChampsDuFormulaire(): void
    {
        $form = self::getContainer()->get(FormFactoryInterface::class)->create(ProductImageType::class, new ProductImage($this->produit()), ['csrf_protection' => false]);

        self::assertTrue($form->has('imageFile'));
        self::assertTrue($form->has('altText'));
        self::assertTrue($form->has('position'));
        self::assertFalse($form->get('imageFile')->isRequired(), 'Le fichier n\'est pas obligatoire à l\'édition.');
    }
}
