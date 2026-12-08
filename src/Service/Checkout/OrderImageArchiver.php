<?php

declare(strict_types=1);

namespace App\Service\Checkout;

use App\Entity\Product;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Archive l'image principale d'un produit au moment de l'achat (audit A2).
 *
 * Le fichier est copié dans `public/uploads/orders/` sous un nom unique et aléatoire : la commande
 * garde ainsi son image même si le produit, son image ou son fichier sont modifiés ou supprimés
 * dans le catalogue. `OrderItem.productImage` porte le nom de la copie (jamais celui du catalogue).
 */
class OrderImageArchiver
{
    private const EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    public function __construct(
        #[Autowire('%app.product_uploads_dir%')]
        private readonly string $productsDir,
        #[Autowire('%app.order_uploads_dir%')]
        private readonly string $ordersDir,
        private readonly Filesystem $filesystem,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return string|null nom du fichier copié (dans le dossier des commandes), null si le produit n'a pas
     *                     d'image exploitable (aucune image, fichier absent ou extension inattendue)
     */
    public function archiveMainImage(Product $product): ?string
    {
        $filename = $product->getMainImage()?->getImageFilename();
        // Le nom vient de la base : on n'accepte qu'un nom de fichier simple (pas de chemin).
        if (null === $filename || '' === $filename || basename($filename) !== $filename) {
            return null;
        }

        $extension = strtolower(pathinfo($filename, \PATHINFO_EXTENSION));
        $source = $this->productsDir.'/'.$filename;
        if (!\in_array($extension, self::EXTENSIONS, true) || !is_file($source)) {
            $this->logger->warning('Image principale introuvable ou invalide : commande sans image archivée.', ['file' => $filename]);

            return null;
        }

        $copyName = bin2hex(random_bytes(16)).'.'.$extension;

        try {
            $this->filesystem->mkdir($this->ordersDir);
            $this->filesystem->copy($source, $this->ordersDir.'/'.$copyName);
        } catch (IOExceptionInterface $e) {
            $this->logger->error('Copie de l\'image de commande impossible : commande sans image archivée.', ['file' => $filename, 'error' => $e->getMessage()]);

            return null;
        }

        return $copyName;
    }

    /** Supprime des copies devenues orphelines (transaction annulée). Sans effet sur un nom invalide. */
    public function discard(string $copyName): void
    {
        if ('' === $copyName || basename($copyName) !== $copyName) {
            return;
        }

        $this->filesystem->remove($this->ordersDir.'/'.$copyName);
    }
}
