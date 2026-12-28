<?php

namespace MichalDoda\LaravelS3Thumbnail;

use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Arr;
use Intervention\Image\Laravel\Facades\Image;

/**
 * @method string getS3ImagePath
 * @method string getImageAltDescription
 */
trait ThumbnailTrait
{
    private function getThumbnailDirectory(string $thumbnailName): string
    {
        $hash = Thumbnail::getThumbnailHash($thumbnailName);
        $fileNameWithoutExtension = Thumbnail::getFileNameWithoutExtension($this->getFileName());
        $publicPath = Thumbnail::getPublicPath();
        $storageAppPublic = storage_path('app/public');

        if (!Thumbnail::getPublicDisk()->exists("$publicPath/$fileNameWithoutExtension/$hash")) {
            Thumbnail::getPublicDisk()->makeDirectory("$publicPath/$fileNameWithoutExtension/$hash");
        }

        return "$storageAppPublic/$publicPath/$fileNameWithoutExtension/$hash";
    }

    private function isThumbnailAlreadyCreated(string $thumbnailName): bool
    {
        $publicPath = Thumbnail::getPublicPath();
        $fileNameWithoutExtension = Thumbnail::getFileNameWithoutExtension($this->getFileName());
        $hash = Thumbnail::getThumbnailHash($thumbnailName);
        return Thumbnail::getPublicDisk()->exists("$publicPath/$fileNameWithoutExtension/$hash");
    }

    /**
     * @param string $thumbnailName
     * @throws MissingThumbnailException|ConfigException|FileNotFoundException
     */
    public function generateThumbnail(string $thumbnailName): void
    {
        if ($this->isThumbnailAlreadyCreated($thumbnailName)) {
            return;
        }

        $config = Thumbnail::getThumbnailsConfig($thumbnailName);
        if ($config === null) {
            throw new MissingThumbnailException("$thumbnailName");
        }

        if (empty($config)) {
            throw new ConfigException('Thumbnail must have at least the default configuration.');
        }

        $directoryToSave = $this->getThumbnailDirectory($thumbnailName);
        $binary = $this->getFileStream();

        foreach ($config as $settings) {
            $img = Image::decodeBinary($binary);

            if (data_get($settings, 'filters.resize')) {
                $resizeWidth = data_get($settings, 'filters.resize.width');
                if ($resizeWidth !== null) {
                    $resizeWidth = min((int) $resizeWidth, $img->width());
                }

                $resizeHeight = data_get($settings, 'filters.resize.height');
                if ($resizeHeight) {
                    $img->resize(width: $resizeWidth, height: (int) $resizeHeight);
                } elseif ($resizeWidth) {
                    $img->scaleDown(width: $resizeWidth);
                }
            }

            if (data_get($settings, 'filters.crop')) {
                $cropHeight = min((int) data_get($settings, 'filters.crop.height'), $img->height());
                $cropWidth = min((int) data_get($settings, 'filters.crop.width'), $img->width());
                $x = (int) (data_get($settings, 'filters.crop.x') ?? 0);
                $y = (int) (data_get($settings, 'filters.crop.y') ?? 0);

                $img->crop($cropWidth, $cropHeight, $x, $y);
            }

            $fileNameToSave = $settings['max_width'] === 'default' ? 'default' : 'w' . $settings['max_width'];
            $quality = (int) data_get($settings, 'quality', Thumbnail::getDefaultQuality());

            $img->save("$directoryToSave/$fileNameToSave.jpeg", quality: $quality);
            $img->save("$directoryToSave/$fileNameToSave.webp", quality: $quality);
        }
    }

    /**
     * @throws MissingThumbnailException
     * @throws FileNotFoundException
     * @throws ConfigException
     */
    public function getThumbnailPath(string $thumbnailName, $option = 'default'): string
    {
        $this->generateThumbnail($thumbnailName);
        $hash = Thumbnail::getThumbnailHash($thumbnailName);
        $fileNameWithoutExtension = Thumbnail::getFileNameWithoutExtension($this->getFileName());
        if ($option !== 'default') {
            $option = "w$option";
        }
        $publicPath = Thumbnail::getPublicPath();
        $format = Thumbnail::getDefaultFormat();
        return "/storage/$publicPath/$fileNameWithoutExtension/$hash/$option.$format";
    }

    /**
     * @param string $thumbnailName
     * @param array $classNames
     * @param bool $lazyLoading
     * @return Application|Factory|View
     * @throws ConfigException|MissingThumbnailException|FileNotFoundException
     */
    public function getThumbnailHtml(string $thumbnailName, array $classNames = [], bool $lazyLoading = false)
    {
        $this->generateThumbnail($thumbnailName);
        $config = Thumbnail::getThumbnailsConfig($thumbnailName);
        if (count($config) === 1) {
            $thumbnailPath = $this->getThumbnailPath($thumbnailName);
            $vars = [
                'alt' => $this->getImageAltDescription(),
                'path' => $thumbnailPath,
                'classNames' => $classNames,
                'lazyLoading' => $lazyLoading,
            ];

            $fullPath = public_path() . $thumbnailPath;
            if (file_exists($fullPath)) {
                $thumbnailImage = Image::decodePath($fullPath);
                $vars['width'] = $thumbnailImage->width();
                $vars['height'] = $thumbnailImage->height();
            }

            return view('s3-thumbnail::default', $vars);
        }

        $queries = [];
        foreach (Arr::pluck($config, 'max_width') as $maxWidth) {
            if ($maxWidth === 'default') {
                continue;
            }
            $queries[] = [
                'width' => (string) $maxWidth,
                'path' => $this->getThumbnailPath($thumbnailName, (string) $maxWidth),
            ];
        }
        return view('s3-thumbnail::queries', [
            'queries' => $queries,
            'alt' => $this->getImageAltDescription(),
            'image' => $this,
            'defaultPath' => $this->getThumbnailPath($thumbnailName),
            'classNames' => $classNames,
            'lazyLoading' => $lazyLoading,
        ]);
    }

    public function getFileName(): string
    {
        return basename($this->getS3ImagePath());
    }

    /**
     * @return array|string|string[]
     */
    public function getFileExtension()
    {
        return pathinfo($this->getS3ImagePath(), PATHINFO_EXTENSION);
    }

    /**
     * @throws FileNotFoundException
     */
    public function getFileStream(): string
    {
        Thumbnail::saveToLocalDisk($this->getS3ImagePath());
        $path = Thumbnail::getOriginalPath() . '/' . $this->getS3ImagePath();
        $contents = Thumbnail::getLocalDisk()->get($path);

        if ($contents === null) {
            throw new FileNotFoundException("File not found at path: $path");
        }

        return $contents;
    }
}