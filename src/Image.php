<?php

namespace Giantpeach\WpModernImages;

class Image
{
    private int $imageId;
    private array $sizes;
    private array $options;
    private ImageProcessor $processor;

    private array $defaultOptions = [
        'retina' => true,
        'picture_class' => '',
        'img_class' => '',
        'alt' => '',
        'loading' => 'lazy',
    ];

    private array $defaultSizeConfig = [
        'w' => 0,
        'h' => 0,
        'fit' => 'cover',
        'q' => 80,
    ];

    public function __construct(int $imageId, array $sizes, array $options = [])
    {
        $this->imageId = $imageId;
        $this->sizes = $sizes;
        $this->options = array_merge(
            $this->defaultOptions,
            apply_filters('gp_modern_images_default_options', $this->defaultOptions),
            $options
        );
        $this->processor = ImageProcessor::getInstance();
    }

    public function render(): string
    {
        if (!$this->imageId || empty($this->sizes)) {
            return '';
        }

        // GIFs are served as uploaded: resizing one means resizing every
        // frame, which took minutes and gigabytes for a 750px animated banner,
        // and a WebP or resized copy would lose the animation anyway.
        if ($this->processor->isPassthrough($this->imageId)) {
            $sources = [];
            $fallbackImg = $this->generateOriginalImg();
        } else {
            $sources = $this->generateSources();
            $fallbackImg = $this->generateFallbackImg();
        }

        if (empty($fallbackImg)) {
            return '';
        }

        $pictureClass = $this->options['picture_class'] ? ' class="' . esc_attr($this->options['picture_class']) . '"' : '';

        $html = '<picture' . $pictureClass . '>' . "\n";
        $html .= $sources ? implode("\n", $sources) . "\n" : '';
        $html .= $fallbackImg;
        $html .= "\n</picture>";

        return apply_filters('gp_modern_images_picture_html', $html, $this->imageId, $this->sizes, $this->options);
    }

    private function generateSources(): array
    {
        $sources = [];
        $sortedSizes = $this->sizes;
        krsort($sortedSizes);

        foreach ($sortedSizes as $breakpoint => $sizeConfig) {
            $config = array_merge($this->defaultSizeConfig, $sizeConfig);
            $imageId = $config['image_id'] ?? $this->imageId;

            $originalFormat = $this->processor->getOriginalFormat($imageId);

            $webpSource = $this->generateSource($imageId, $config, 'webp', $breakpoint);
            if ($webpSource) {
                $sources[] = $webpSource;
            }

            if ($originalFormat !== 'webp') {
                $fallbackSource = $this->generateSource($imageId, $config, $originalFormat, $breakpoint);
                if ($fallbackSource) {
                    $sources[] = $fallbackSource;
                }
            }
        }

        return $sources;
    }

    private function generateSource(int $imageId, array $config, string $format, int $breakpoint): ?string
    {
        $url1x = $this->processor->url($imageId, $config, $format);
        if (!$url1x) {
            return null;
        }

        $srcset = esc_url($url1x) . ' 1x';

        if ($this->options['retina']) {
            $retinaConfig = array_merge($config, [
                'w' => $config['w'] * 2,
                'h' => $config['h'] * 2,
            ]);
            $url2x = $this->processor->url($imageId, $retinaConfig, $format);
            if ($url2x) {
                $srcset .= ', ' . esc_url($url2x) . ' 2x';
            }
        }

        $mimeType = $this->processor->getMimeType($format);
        $mediaAttr = $breakpoint > 0 ? ' media="(min-width: ' . $breakpoint . 'px)"' : '';

        return sprintf(
            '<source%s srcset="%s" type="%s">',
            $mediaAttr,
            $srcset,
            esc_attr($mimeType)
        );
    }

    private function generateOriginalImg(): string
    {
        $url = wp_get_attachment_url($this->imageId);

        if (!$url) {
            return '';
        }

        return sprintf(
            '<img src="%s" alt="%s"%s%s>',
            esc_url($url),
            esc_attr($this->altText()),
            $this->imgClassAttr(),
            $this->loadingAttr()
        );
    }

    private function altText(): string
    {
        return $this->options['alt'] ?: (string) get_post_meta($this->imageId, '_wp_attachment_image_alt', true);
    }

    private function imgClassAttr(): string
    {
        return $this->options['img_class'] ? ' class="' . esc_attr($this->options['img_class']) . '"' : '';
    }

    private function loadingAttr(): string
    {
        return $this->options['loading'] ? ' loading="' . esc_attr($this->options['loading']) . '"' : '';
    }

    private function generateFallbackImg(): string
    {
        $smallestBreakpoint = min(array_keys($this->sizes));
        $sizeConfig = $this->sizes[$smallestBreakpoint];
        $config = array_merge($this->defaultSizeConfig, $sizeConfig);
        $imageId = $config['image_id'] ?? $this->imageId;

        $originalFormat = $this->processor->getOriginalFormat($imageId);

        $url1x = $this->processor->url($imageId, $config, $originalFormat);
        if (!$url1x) {
            return '';
        }

        $srcset = esc_url($url1x) . ' 1x';

        if ($this->options['retina']) {
            $retinaConfig = array_merge($config, [
                'w' => $config['w'] * 2,
                'h' => $config['h'] * 2,
            ]);
            $url2x = $this->processor->url($imageId, $retinaConfig, $originalFormat);
            if ($url2x) {
                $srcset .= ', ' . esc_url($url2x) . ' 2x';
            }
        }

        $alt = $this->options['alt'] ?: get_post_meta($this->imageId, '_wp_attachment_image_alt', true);
        $imgClass = $this->options['img_class'] ? ' class="' . esc_attr($this->options['img_class']) . '"' : '';
        $loading = $this->options['loading'] ? ' loading="' . esc_attr($this->options['loading']) . '"' : '';

        return sprintf(
            '<img src="%s" srcset="%s" alt="%s"%s%s>',
            esc_url($url1x),
            $srcset,
            esc_attr($alt),
            $imgClass,
            $loading
        );
    }
}
