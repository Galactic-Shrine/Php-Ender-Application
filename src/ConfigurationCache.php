<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Ender\Storage\DocumentCodec;

/** Disposable, data-only cache. No environment values are resolved or PHP files executed. */
final readonly class ConfigurationCache
{
    private const FORMAT = 1;
    private string $Path;

    public function __construct(private string $Directory, string $Identity)
    {
        $this->Path = $Directory . '/' . hash('sha256', self::FORMAT . ':' . $Identity) . '.json';
    }

    public function Read(int $Revision): ?array
    {
        if ($Revision < 1 || !$this->SafeDirectory() || is_link($this->Path)) { return null; }
        $Json = @file_get_contents($this->Path, false, null, 0, DocumentCodec::MAX_BYTES + 4097);
        if ($Json === false || strlen($Json) > DocumentCodec::MAX_BYTES + 4096) { return null; }
        try {
            $Entry = json_decode($Json, true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($Entry) || ($Entry['format'] ?? null) !== self::FORMAT
                || ($Entry['revision'] ?? null) !== $Revision || !is_array($Entry['definitions'] ?? null)
                || !is_string($Entry['checksum'] ?? null)) { return null; }
            $Definitions = $Entry['definitions'];
            if (!hash_equals($Entry['checksum'], hash('sha256', DocumentCodec::Encode($Definitions)))) { return null; }
            ConfigurationDocument::Validate($Definitions);
            if (array_key_exists('environments', $Definitions)) { return null; }
            return $Definitions;
        } catch (\JsonException|\InvalidArgumentException|\RuntimeException) { return null; }
    }

    public function Write(int $Revision, array $Definitions): void
    {
        if ($Revision < 1 || !$this->SafeDirectory()) { return; }
        try {
            $Encoded = DocumentCodec::Encode($Definitions);
            $Json = json_encode(['format' => self::FORMAT, 'revision' => $Revision,
                'checksum' => hash('sha256', $Encoded), 'definitions' => $Definitions],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        } catch (\JsonException|\InvalidArgumentException) { return; }
        if (!is_dir($this->Directory) && !@mkdir($this->Directory, 0700, true) && !is_dir($this->Directory)) { return; }
        if (!$this->SafeDirectory() || is_link($this->Path)) { return; }
        $Temporary = $this->Directory . '/' . bin2hex(random_bytes(16)) . '.tmp';
        $PreviousMask = umask(0077);
        try { $Handle = @fopen($Temporary, 'x+b'); }
        finally { umask($PreviousMask); }
        if ($Handle === false) { return; }
        try {
            $Offset = 0;
            while ($Offset < strlen($Json)) {
                $Written = @fwrite($Handle, substr($Json, $Offset));
                if ($Written === false || $Written === 0) { return; }
                $Offset += $Written;
            }
            if (!@fflush($Handle)) { return; }
            fclose($Handle);
            $Handle = null;
            // Same-directory rename publishes a complete file; readers never observe a partial write.
            @rename($Temporary, $this->Path);
        } finally {
            if (is_resource($Handle)) { fclose($Handle); }
            if (is_file($Temporary)) { @unlink($Temporary); }
        }
    }

    private function SafeDirectory(): bool
    {
        for ($Path = $this->Directory; ; $Path = $Parent) {
            if (is_link($Path) || (file_exists($Path) && !is_dir($Path))) { return false; }
            $Parent = dirname($Path);
            if ($Parent === $Path || $Path === '.') { return true; }
        }
    }
}
