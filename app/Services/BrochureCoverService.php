<?php

namespace App\Services;

use App\Models\Author;
use App\Models\Image;
use App\Models\Setting;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager as InterventionImageManager;
use InvalidArgumentException;
use Throwable;

/**
 * Image d'illustration (couverture) d'une brochure ou d'une version EN / IT.
 *
 * La couverture est le fichier images/… (champ path) et sa vignette
 * 300 × 300 images/thumbnails/thumb_… (thumbnail_path), distincts du fichier
 * téléchargeable (pdf_path). Une nouvelle couverture est écrite sous un nom
 * libre (l'adresse change, les caches du site aussi) ; l'ancienne n'est
 * effacée qu'une fois la brochure enregistrée (deleteReplaced).
 */
class BrochureCoverService
{
    public const MIME_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    public const EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    /**
     * Image par défaut : celle de l'auteur, sinon l'image globale.
     */
    public function defaultImagePath(?int $authorId): ?string
    {
        if ($authorId) {
            $author = Author::find($authorId);
            if ($author && $author->hasDefaultImage()) {
                return $author->default_image_path;
            }
        }

        $globalPath = Setting::get('default_brochure_image_path');
        if ($globalPath && Storage::disk('public')->exists($globalPath)) {
            return $globalPath;
        }

        return null;
    }

    /**
     * Écrit la nouvelle couverture d'un document, à partir d'une image
     * envoyée ou d'un fichier du disque public (image par défaut, couverture
     * de la brochure française). L'ancienne couverture n'est pas touchée.
     *
     * @return array{filename: string, path: string, url: string, thumbnail_path: string, mime_type: ?string, width: int, height: int}
     */
    public function store(Image $document, UploadedFile|string $source): array
    {
        $disk = Storage::disk('public');

        if ($source instanceof UploadedFile) {
            $extension = strtolower($source->getClientOriginalExtension());
            if (! in_array($source->getMimeType(), self::MIME_TYPES, true)
                || ! in_array($extension, self::EXTENSIONS, true)) {
                throw new InvalidArgumentException('L\'image doit être un JPG, un PNG, un GIF ou un WebP.');
            }
            $path = $source->storeAs('images', $this->uniqueName($this->baseName($document), $extension), 'public');
            $mimeType = $source->getMimeType();
        } else {
            if (! $source || ! $disk->exists($source)) {
                throw new InvalidArgumentException('L\'image choisie est introuvable.');
            }
            $extension = strtolower(pathinfo($source, PATHINFO_EXTENSION)) ?: 'jpg';
            $path = 'images/'.$this->uniqueName($this->baseName($document), $extension);
            $disk->copy($source, $path);
            $mimeType = $disk->mimeType($path) ?: null;
        }

        try {
            // Image envoyée : recompressée comme à l'ajout d'une brochure ;
            // image du disque : déjà traitée, copiée telle quelle.
            $cover = $this->process($path, $source instanceof UploadedFile);
        } catch (Throwable $e) {
            $this->deleteFiles([$path, 'images/thumbnails/thumb_'.basename($path)]);
            throw new InvalidArgumentException('L\'image n\'a pas pu être lue : choisissez un autre fichier.', 0, $e);
        }

        return [
            'filename' => basename($path),
            'path' => $path,
            'url' => $path,
            'thumbnail_path' => $cover['thumbnail_path'],
            'mime_type' => $mimeType,
            'width' => $cover['width'],
            'height' => $cover['height'],
        ];
    }

    /**
     * Couverture et vignette 300 × 300, comme à l'ajout d'une brochure.
     *
     * @return array{path: string, thumbnail_path: string, width: int, height: int}
     */
    public function process(string $path, bool $compress = true): array
    {
        $disk = Storage::disk('public');
        $fullPath = $disk->path($path);

        $manager = new InterventionImageManager(new Driver);
        $image = $manager->read($fullPath);
        $width = $image->width();
        $height = $image->height();
        if ($compress) {
            $image->save($fullPath, quality: 85);
        }

        $thumbnailPath = 'images/thumbnails/thumb_'.basename($path);
        $thumbnailFullPath = $disk->path($thumbnailPath);
        if (! is_dir(dirname($thumbnailFullPath))) {
            mkdir(dirname($thumbnailFullPath), 0755, true);
        }
        $manager->read($fullPath)->cover(300, 300)->save($thumbnailFullPath, quality: 80);

        return [
            'path' => $path,
            'thumbnail_path' => $thumbnailPath,
            'width' => $width,
            'height' => $height,
        ];
    }

    /**
     * Efface l'ancienne couverture et son ancienne vignette d'un document
     * enregistré avec une nouvelle couverture, sauf un fichier encore utilisé
     * (par ce document ou un autre, corbeille comprise).
     *
     * @param  array<int, ?string>  $previousPaths
     */
    public function deleteReplaced(Image $document, array $previousPaths): void
    {
        foreach (array_unique(array_filter($previousPaths)) as $path) {
            if (in_array($path, [$document->path, $document->thumbnail_path, $document->pdf_path], true)) {
                continue;
            }

            $usedElsewhere = Image::withTrashed()
                ->whereKeyNot($document->id)
                ->where(fn ($query) => $query->where('path', $path)
                    ->orWhere('thumbnail_path', $path)
                    ->orWhere('pdf_path', $path))
                ->exists();

            if (! $usedElsewhere) {
                $this->deleteFiles([$path]);
            }
        }
    }

    /**
     * Efface des fichiers du disque public (couverture écrite puis abandonnée).
     *
     * @param  array<int, ?string>  $paths
     */
    public function deleteFiles(array $paths): void
    {
        $disk = Storage::disk('public');
        foreach (array_filter($paths) as $path) {
            if ($disk->exists($path)) {
                $disk->delete($path);
            }
        }
    }

    /**
     * Nom des fichiers : celui de la brochure ; pour une version, celui de sa
     * brochure suivi de la langue (guide-pratique-en.jpg).
     */
    private function baseName(Image $document): string
    {
        if ($document->isVersion()) {
            $main = $document->versionOf;
            $base = $main?->slug ?: Str::slug($main?->title ?: ($document->title ?: 'brochure'));

            return Str::limit($base ?: 'brochure', 150, '').'-'.$document->language;
        }

        $base = $document->slug ?: Str::slug($document->title ?: pathinfo((string) $document->name, PATHINFO_FILENAME));

        return Str::limit($base ?: 'brochure', 150, '');
    }

    /**
     * Nom libre dans images/ et dans images/thumbnails/ (vignette thumb_…).
     */
    private function uniqueName(string $base, string $extension): string
    {
        $disk = Storage::disk('public');
        $name = $base.'.'.$extension;
        $n = 1;
        while ($disk->exists('images/'.$name) || $disk->exists('images/thumbnails/thumb_'.$name)) {
            $name = $base.'-'.$n++.'.'.$extension;
        }

        return $name;
    }
}
