<?php

declare(strict_types=1);

namespace App\Form\Admin;

use App\Entity\Product;
use App\Entity\ProductImage;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Vich\UploaderBundle\Form\Type\VichImageType;

/**
 * Une image de produit dans le formulaire du back-office (entrée de la collection `images`).
 *
 * `ProductImage` exige son produit à la construction : `empty_data` le retrouve dans le formulaire parent
 * (entrée -> collection -> formulaire du produit). Type MIME, taille et nom régénéré (SmartUniqueNamer) :
 * contraintes de l'entité et configuration de `vich_uploader`.
 */
/** @extends AbstractType<ProductImage> */
final class ProductImageType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('imageFile', VichImageType::class, [
                'label' => 'Image (JPEG, PNG ou WebP, 2 Mo maximum)',
                'required' => false,
                'allow_delete' => false,
                'download_uri' => false,
                'image_uri' => true,
                'asset_helper' => true,
            ])
            ->add('altText', TextType::class, [
                'label' => 'Texte alternatif',
                'required' => false,
            ])
            ->add('position', IntegerType::class, [
                'label' => 'Position (0 = image principale)',
                'empty_data' => '0',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ProductImage::class,
            'empty_data' => static function (FormInterface $form): ProductImage {
                $product = $form->getParent()?->getParent()?->getData();
                if (!$product instanceof Product) {
                    throw new \LogicException('ProductImageType doit être imbriqué dans le formulaire d\'un produit.');
                }

                return new ProductImage($product);
            },
        ]);
    }
}
