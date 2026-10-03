<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Backend;

use Contao\Config;
use Contao\File;
use Contao\FileUpload;
use Contao\Message;
use Contao\System;
use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Symfony\Component\Filesystem\Path;

/**
 * Uploader für DC_Folder::move() in der Konsole: FileUpload liest $_FILES und verlangt is_uploaded_file(), beides
 * scheitert in der CLI still. move() instanziiert BackendUser->uploader ohne Argumente, darum kommt der Auftrag über
 * statischen Zustand. Übernimmt die Prüfungen von FileUpload::uploadTo() (Bildgröße, SVG bereinigen, Verkleinerung);
 * Name, Endung und Größe prüft FileWriter vorher. Anders als Contao:
 * - überschreibt nur mit ausdrücklichem Auftrag und nur eine Datei genau dieses Namens; sonst legt link() das Ziel
 *   atomar exklusiv an (kein Wettlauf zwischen Prüfung und Schreiben);
 * - ändert die Bytes (Verkleinerung) vor dem Ersetzen auf einer Teildatei; scheitert das, bleibt das Ziel unberührt;
 * - jede Ablehnung ist eine Ausnahme statt einer Meldung (Message::generate() leert den Bag, bevor move() zurückkehrt).
 * Danach laufen DBAFS, postUpload-Hooks und Ordner-Hash unverändert in move().
 *
 * @internal
 */
class AgentUpload extends FileUpload
{
    /** @var array{folder: string, name: string, source: string, overwrite: bool, dryRun: bool}|null */
    public static array|null $job = null;

    /** Probelauf: alle Prüfungen bestanden, nichts geschrieben. */
    public static bool $validated = false;

    /** Geschriebener Pfad (vor den Hooks). */
    public static string|null $written = null;

    /** @var list<string>|null Pfade nach allen postUpload-Hooks (UploadedFilesListener), z. B. nach Umbenennen */
    public static array|null $final = null;

    public static bool $resized = false;

    /** Eine vorhandene Datei genau dieses Namens wird (bzw. würde im Probelauf) ersetzt. */
    public static bool $replaced = false;

    /** Sicherung der ersetzten Datei (Punktdatei im Zielordner), bis FileWriter den Upload bestätigt oder zurückspielt. */
    public static string|null $backup = null;

    public static function reset(): void
    {
        self::$job = self::$written = self::$final = self::$backup = null;
        self::$validated = self::$resized = self::$replaced = false;
    }

    /**
     * Gleicher Name auf Dateisystemen, die Groß-/Kleinschreibung oder Unicode-Formen nicht unterscheiden.
     */
    public static function sameName(string $a, string $b): bool
    {
        $fold = static fn (string $name): string => mb_strtolower((string) (\Normalizer::normalize($name, \Normalizer::FORM_C) ?: $name));

        return $fold($a) === $fold($b);
    }

    public function uploadTo($strTarget)
    {
        $job = self::$job ?? throw new \LogicException('No agent upload is pending.');
        self::$job = null;

        if ($strTarget !== $job['folder']) {
            throw new \LogicException(\sprintf('Upload folder "%s" differs from the requested "%s".', $strTarget, $job['folder']));
        }

        $root = (string) System::getContainer()->getParameter('kernel.project_dir');
        $target = $strTarget.'/'.$job['name'];
        $absolute = $root.'/'.$target;
        $source = $job['source'];
        $extension = Path::getExtension($job['name'], true);

        // Wie FileUpload: zu große Bilder ablehnen, falls so eingestellt (sonst verkleinern, siehe unten).
        if (\in_array($extension, ['gif', 'jpg', 'jpeg', 'png', 'webp', 'avif', 'heic', 'jxl'], true) && Config::get('imageWidth') && Config::get('imageHeight') && System::getContainer()->getParameter('contao.image.reject_large_uploads')) {
            $size = @getimagesize($source);

            if (false === $size) {
                throw new AgentException('validation', 'The image could not be read.', ['file' => 'invalid image']);
            }

            if ($size[0] > Config::get('imageWidth') || $size[1] > Config::get('imageHeight')) {
                throw new AgentException('validation', \sprintf('The image is larger than %sx%s pixels.', Config::get('imageWidth'), Config::get('imageHeight')), ['file' => 'too large']);
            }
        }

        // Bereinigt die Kopie (Skripte, Ereignis-Attribute); ungültiges SVG wird abgelehnt.
        if (\in_array($extension, ['svg', 'svgz'], true) && !static::sanitizeSvg($source)) {
            throw new AgentException('validation', 'Invalid SVG: it could not be parsed and sanitized.', ['file' => 'invalid SVG']);
        }

        $replace = self::$replaced = $this->existing($strTarget, \dirname($absolute), $job['name'], $job['overwrite']);

        if ($job['dryRun']) {
            self::$validated = true;

            return [];
        }

        // Teildatei als Punktdatei im Zielordner: dasselbe Dateisystem (link/rename sind atomar), und Contaos Abgleich
        // übergeht Punktdateien (Dbafs::getFilesystemItems), nimmt sie also nie in tl_files auf. Die Endung bleibt für
        // die Bilderkennung der Verkleinerung.
        $partial = $strTarget.'/.agent-upload-'.bin2hex(random_bytes(6)).('' === $extension ? '' : '.'.$extension);

        try {
            if (!@copy($source, $root.'/'.$partial)) {
                throw new \RuntimeException(\sprintf('Could not write "%s".', $target));
            }

            @chmod($root.'/'.$partial, 0666 & ~umask());
            self::$resized = $this->resize($partial, $job['name']);

            if ($replace) {
                // Die alte Datei bleibt als harter Link erhalten, bis Hooks (Kompression) und Nachprüfung bestanden
                // sind; scheitert danach etwas, spielt FileWriter sie zurück.
                $backup = $strTarget.'/.agent-backup-'.bin2hex(random_bytes(6)).('' === $extension ? '' : '.'.$extension);

                if (!@link($absolute, $root.'/'.$backup)) {
                    throw new \RuntimeException(\sprintf('Could not back up "%s" before replacing it; nothing was changed.', $target));
                }

                // Nur eine vorhandene Datei genau dieses Namens (--overwrite), atomar ersetzt.
                if (!@rename($root.'/'.$partial, $absolute)) {
                    @unlink($root.'/'.$backup);

                    throw new \RuntimeException(\sprintf('Could not replace "%s".', $target));
                }

                self::$backup = $backup;
            } elseif (!@link($root.'/'.$partial, $absolute)) {
                // Exklusiv: link() scheitert, wenn das Ziel inzwischen existiert (auch in anderer Schreibweise).
                if (file_exists($absolute) || is_link($absolute)) {
                    throw new AgentException('conflict', \sprintf('"%s" was created by someone else in the meantime; nothing was overwritten.', $target));
                }

                throw new \RuntimeException(\sprintf('Could not create "%s".', $target));
            }
        } finally {
            @unlink($root.'/'.$partial);
        }

        System::getContainer()->get('monolog.logger.contao.files')->info('File "'.$target.'" has been uploaded');
        self::$written = $target;

        return [$target];
    }

    /**
     * Vorhandener Eintrag gleichen Namens (ohne Beachtung von Schreibweise und Unicode-Form): ohne --overwrite Konflikt,
     * mit --overwrite nur für eine reguläre Datei genau dieses Namens.
     *
     * @return bool true = genau diese Datei wird ersetzt
     */
    private function existing(string $folder, string $absoluteFolder, string $name, bool $overwrite): bool
    {
        $entries = scandir($absoluteFolder);

        if (false === $entries) {
            throw new \RuntimeException(\sprintf('The folder "%s" cannot be read; the upload is refused.', $folder));
        }

        foreach ($entries as $entry) {
            if (!self::sameName($entry, $name)) {
                continue;
            }

            if (!$overwrite) {
                throw new AgentException('conflict', \sprintf('"%s/%s" already exists; pass --overwrite to replace its content (the UUID stays).', $folder, $entry));
            }

            if ($entry !== $name || !is_file($absoluteFolder.'/'.$entry) || is_link($absoluteFolder.'/'.$entry)) {
                throw new AgentException('conflict', \sprintf('"%s/%s" exists and is not the same file name or not a regular file; it cannot be overwritten.', $folder, $entry));
            }

            return true;
        }

        return false;
    }

    /**
     * Wie FileUpload::resizeUploadedImage(), aber auf der Teildatei und mit dem endgültigen Namen in Meldung und Protokoll.
     */
    private function resize(string $partial, string $name): bool
    {
        if (Config::get('imageWidth') < 1 && Config::get('imageHeight') < 1) {
            return false;
        }

        $file = new File($partial);

        if (!$file->isSvgImage && !$file->isGdImage) {
            return false;
        }

        $size = $file->imageSize;

        if (!isset($size[0], $size[1])) {
            return false;
        }

        [$width, $height] = $size;

        if (Config::get('imageWidth') > 0 && $width > Config::get('imageWidth')) {
            [$width, $height] = [Config::get('imageWidth'), round(Config::get('imageWidth') * $height / $width)];
        }

        if (Config::get('imageHeight') > 0 && $height > Config::get('imageHeight')) {
            [$width, $height] = [round(Config::get('imageHeight') * $width / $height), Config::get('imageHeight')];
        }

        if ([$width, $height] === [$size[0], $size[1]]) {
            return false;
        }

        // Wirft bei unlesbarem Bild; das Ziel ist dann noch unberührt.
        $file->resizeTo($width, $height);

        Message::addInfo(\sprintf($GLOBALS['TL_LANG']['MSC']['fileResized'], $name));
        System::getContainer()->get('monolog.logger.contao.files')->info('File "'.\dirname($partial).'/'.$name.'" was scaled down to the maximum dimensions');

        return true;
    }
}
