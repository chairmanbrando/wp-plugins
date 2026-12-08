<?php

class SocialifyImage {

    private $config;

    // The image processor and the image itself.
    private $magic;
    private $image;

    // Sometimes shit breaks.
    public $error;

    public function __construct(int $maxw, int $maxh, bool $copy) {
        $this->config = new stdClass;
        $this->config->maxw = $maxw;
        $this->config->maxh = $maxh;
        $this->config->copy = $copy;

        // To be filled out during/after processing.
        $this->image = new stdClass;
        $this->image->temp = null;
        $this->image->blob = null;
        $this->image->mime = null;
        $this->image->type = null;
        $this->image->name = null;
    }

    // ----- @publics ------------------------------------------------------- //

    public function get_data(): stdClass {
        return $this->image;
    }

    public function process(array $image, string $outputType): bool {
        if ($image['error']) {
            $this->error = $image['error'];
            return false;
        }

        $this->image->temp = $image['tmp_name'];
        $this->magic       = new Imagick;

        $this->magic->readImage($this->image->temp);

        if (! $this->magic->valid()) {
            $this->error = true;
            return false;
        }

        // Orient first: rotating can swap width and height, which `resize()`
        // relies on, and `strip_exif()` throws away the orientation flag.
        $this->auto_orient();
        $this->resize($outputType);
        $this->strip_exif();

        $this->image->blob = base64_encode($this->magic->getImageBlob());
        $this->image->mime = $this->magic->getImageMimeType();
        $this->image->type = $outputType;

        // Drop the original extension before sanitizing, otherwise `photo.jpg`
        // becomes `photo-jpg`. The output template adds the new extension.
        $this->image->name = sanitize_title(pathinfo($image['name'], PATHINFO_FILENAME)) . '-stripped';

        if ($this->config->copy) {
            $this->save_copy($image['name']);
        }

        return $this->magic->clear();
    }

    // ----- @privates ------------------------------------------------------ //

    private function resize(string $type, int $quality = 75): void {
        $ow = $nw = $this->magic->getImageWidth();
        $oh = $nh = $this->magic->getImageHeight();

        $this->magic->setImageFormat($type);

        if ($type === 'JPEG') {
            $this->magic->setCompressionQuality(
                apply_filters('socialify_quality', $quality)
            );
        }

        // Set new width and height while keeping aspect ratio.
        if ($ow / $oh > 1 && $ow > $this->config->maxw) {
            $nw = $this->config->maxw;
            $nh = ($this->config->maxw / $ow) * $oh;
        }

        if ($ow / $oh <= 1 && $oh > $this->config->maxh) {
            $nh = $this->config->maxh;
            $nw = ($this->config->maxh / $oh) * $ow;
        }

        if ($nw !== $ow) {
            // Lanczos is slow/"slow" but much better than `scaleImage()`.
            $this->magic->resizeImage(intval($nw), intval($nh), Imagick::FILTER_LANCZOS, 1);
        }
    }

    /**
     * Cameras often store pixels sideways and set an EXIF orientation flag
     * telling viewers how to display them. Since we strip EXIF, bake that
     * orientation into the pixels themselves first.
     */
    private function auto_orient(): void {
        switch ($this->magic->getImageOrientation()) {
            case Imagick::ORIENTATION_TOPRIGHT:    // 2
                $this->magic->flopImage();
                break;
            case Imagick::ORIENTATION_BOTTOMRIGHT: // 3
                $this->magic->rotateImage('#000', 180);
                break;
            case Imagick::ORIENTATION_BOTTOMLEFT:  // 4
                $this->magic->flipImage();
                break;
            case Imagick::ORIENTATION_LEFTTOP:     // 5
                $this->magic->transposeImage();
                break;
            case Imagick::ORIENTATION_RIGHTTOP:    // 6
                $this->magic->rotateImage('#000', 90);
                break;
            case Imagick::ORIENTATION_RIGHTBOTTOM: // 7
                $this->magic->transverseImage();
                break;
            case Imagick::ORIENTATION_LEFTBOTTOM:  // 8
                $this->magic->rotateImage('#000', -90);
                break;
            default: // 0 (undefined) or 1 (already upright)
                return;
        }

        $this->magic->setImageOrientation(Imagick::ORIENTATION_TOPLEFT);
    }

    private function save_copy(string $original): bool {
        $to = wp_upload_dir()['basedir'] . '/socialify';

        if (! file_exists($to)) {
            mkdir($to);
        }

        $ext  = preg_replace('/[^a-z0-9]/', '', strtolower(pathinfo($original, PATHINFO_EXTENSION)));
        $name = sprintf(
            '%s--%s',
            sanitize_title($_SERVER['REMOTE_ADDR']),
            sanitize_title(pathinfo($original, PATHINFO_FILENAME))
        );
        $to   = $ext ? "{$to}/{$name}.{$ext}" : "{$to}/{$name}";

        return move_uploaded_file($this->image->temp, $to);
    }

    private function strip_exif(): void {
        $profiles = $this->magic->getImageProfiles('icc', true);

        // This kills *everything* including a color profile we want to keep.
        $this->magic->stripImage();

        if ($profiles) {
            $this->magic->profileImage('icc', $profiles['icc']);
        }
    }

}
