<?php
namespace Kanboard\Plugin\LanParty\Model;

/**
 * Checks a decoded game.json against the v1.1 manifest contract.
 * Returns one "<field>: <problem>" string per broken rule; an empty list means valid.
 */
class ManifestValidator
{
    public const SLUG_PATTERN = '/^[a-z][a-z0-9-]{1,31}$/';
    private const LAUNCH_PLUGIN_PATTERN = '^[A-Za-z0-9_]+$';
    private const LAUNCH_CONTROLLER_PATTERN = '^[A-Z][A-Za-z0-9]*Controller$';
    private const LAUNCH_ACTION_PATTERN = '^[a-z][A-Za-z0-9]*$';
    private const KINDS = ['original', 'engine'];
    private const MODES = ['solo', 'async', 'realtime'];
    private const ORDERS = ['high', 'low'];
    private const SCORING_MODE_ID_PATTERN = '^[a-z][a-z0-9-]{0,31}$';
    private const MAX_PLAYERS = 16;

    public function validate(array $manifest): array
    {
        $errors = [];

        $slug = $manifest['slug'] ?? null;
        if (! is_string($slug) || ! preg_match(self::SLUG_PATTERN, $slug)) {
            $errors[] = 'slug: must match ^[a-z][a-z0-9-]{1,31}$';
        }

        $this->requireString($errors, $manifest, 'title', 40);
        $this->requireString($errors, $manifest, 'version');
        $this->requireString($errors, $manifest, 'licence');
        $this->requireString($errors, $manifest, 'content_licence');

        if (array_key_exists('tagline', $manifest)
            && (! is_string($manifest['tagline']) || mb_strlen($manifest['tagline']) > 80)) {
            $errors[] = 'tagline: must be a string of at most 80 characters';
        }

        if (! in_array($manifest['kind'] ?? null, self::KINDS, true)) {
            $errors[] = 'kind: must be original or engine';
        }

        $hasLaunch = array_key_exists('launch', $manifest);
        if ($hasLaunch) {
            if (array_key_exists('entry', $manifest)) {
                $errors[] = 'launch: not allowed with entry';
            }
            $this->validateLaunch($errors, $manifest['launch']);
        } elseif ($this->requireString($errors, $manifest, 'entry', required: 'required unless launch is set')
            && ! self::isSafeRelativePath($manifest['entry'])) {
            $errors[] = 'entry: must be a relative path inside the game folder';
        }

        $this->validateArt($errors, $manifest['art'] ?? null);
        $this->validatePlayers($errors, $manifest['players'] ?? null);
        $this->validateModes($errors, $manifest['modes'] ?? null);

        if (array_key_exists('scoring', $manifest)) {
            $this->validateScoring($errors, $manifest['scoring'], $hasLaunch);
        }
        if (array_key_exists('files', $manifest)) {
            if (! $hasLaunch) {
                $this->validateFiles($errors, $manifest['files']);
            } elseif ($manifest['files'] !== []) {
                $errors[] = 'files: must be empty with launch';
            }
        }

        return $errors;
    }

    /**
     * Relative, no `..` segment, no leading slash (so no `//host`), and none of `\` (browsers read it as `/`),
     * `:` (scheme, data: URI, drive letter), `%`, `?` or `#` (browsers decode %2e%2e to `..`; query/fragment
     * change the URL) anywhere.
     */
    public static function isSafeRelativePath(string $path): bool
    {
        if ($path === '' || $path[0] === '/' || strpbrk($path, '\\:%?#') !== false) {
            return false;
        }
        return ! in_array('..', explode('/', $path), true);
    }

    private function requireString(
        array &$errors,
        array $data,
        string $field,
        ?int $max = null,
        string $prefix = '',
        string $required = 'required',
    ): bool {
        $value = $data[$field] ?? null;
        if (! is_string($value) || trim($value) === '') {
            $errors[] = $prefix.$field.': '.$required;
            return false;
        }
        if ($max !== null && mb_strlen($value) > $max) {
            $errors[] = $prefix.$field.': must be at most '.$max.' characters';
            return false;
        }
        return true;
    }

    private function validateLaunch(array &$errors, mixed $launch): void
    {
        $patterns = [
            'plugin' => self::LAUNCH_PLUGIN_PATTERN,
            'controller' => self::LAUNCH_CONTROLLER_PATTERN,
            'action' => self::LAUNCH_ACTION_PATTERN,
        ];
        if (! is_array($launch) || count($launch) !== count($patterns) || array_diff_key($patterns, $launch) !== []) {
            $errors[] = 'launch: must be an object with plugin, controller and action';
            return;
        }

        foreach ($patterns as $field => $pattern) {
            if (! is_string($launch[$field]) || ! preg_match('/'.$pattern.'/D', $launch[$field])) {
                $errors[] = 'launch.'.$field.': must match '.$pattern;
            }
        }
    }

    private function validateArt(array &$errors, mixed $art): void
    {
        $art = is_array($art) ? $art : [];
        // Art renders as a same-origin <img src> on the launcher: it must stay inside the game folder.
        if ($this->requireString($errors, $art, 'cover', null, 'art.') && ! self::isSafeRelativePath($art['cover'])) {
            $errors[] = 'art.cover: must be a relative path inside the game folder';
        }
        if (array_key_exists('hero', $art)
            && (! is_string($art['hero']) || trim($art['hero']) === '' || ! self::isSafeRelativePath($art['hero']))) {
            $errors[] = 'art.hero: must be a relative path inside the game folder';
        }
    }

    private function validatePlayers(array &$errors, mixed $players): void
    {
        $players = is_array($players) ? $players : [];
        $min = $players['min'] ?? null;
        $max = $players['max'] ?? null;

        if (! is_int($min) || $min < 1) {
            $errors[] = 'players.min: must be an integer of at least 1';
            $min = null;
        }
        if (! is_int($max) || $max < 1 || $max > self::MAX_PLAYERS) {
            $errors[] = 'players.max: must be an integer from 1 to '.self::MAX_PLAYERS;
        } elseif ($min !== null && $max < $min) {
            $errors[] = 'players.max: must not be below players.min';
        }
    }

    private function validateModes(array &$errors, mixed $modes): void
    {
        if (! is_array($modes) || ! array_is_list($modes) || $modes === []) {
            $errors[] = 'modes: must be a non-empty list';
            return;
        }
        foreach ($modes as $mode) {
            if (! in_array($mode, self::MODES, true)) {
                $errors[] = 'modes: must only contain solo, async or realtime';
                return;
            }
        }
    }

    private function validateScoring(array &$errors, mixed $scoring, bool $hasLaunch): void
    {
        if (! is_array($scoring) || array_is_list($scoring)) {
            $errors[] = 'scoring: must be an object';
            return;
        }
        if (! in_array($scoring['order'] ?? null, self::ORDERS, true)) {
            $errors[] = 'scoring.order: must be high or low';
        }
        $this->requireString($errors, $scoring, 'unit', 12, 'scoring.');
        if (! is_int($scoring['max'] ?? null) || $scoring['max'] < 1) {
            $errors[] = 'scoring.max: must be an integer of at least 1';
        }
        if (array_key_exists('ruleset', $scoring)
            && (! is_string($scoring['ruleset']) || mb_strlen($scoring['ruleset']) > 32)) {
            $errors[] = 'scoring.ruleset: must be a string of at most 32 characters';
        }
        if (array_key_exists('modes', $scoring)) {
            $this->validateScoringModes($errors, $scoring['modes']);
        }
        foreach (['shared', 'deterministic'] as $flag) {
            if (array_key_exists($flag, $scoring) && ! is_bool($scoring[$flag])) {
                $errors[] = 'scoring.'.$flag.': must be true or false';
            }
        }
        if (array_key_exists('display', $scoring)) {
            $display = $scoring['display'];
            if (! is_array($display) || array_is_list($display)) {
                $errors[] = 'scoring.display: must be an object';
            } else {
                if (! is_int($display['decimals'] ?? null) || $display['decimals'] < 0 || $display['decimals'] > 3) {
                    $errors[] = 'scoring.display.decimals: must be an integer from 0 to 3';
                }
                $this->requireString($errors, $display, 'unit', 12, 'scoring.display.');
            }
        }
        // Optional: the shortest plausible run, in seconds, before a score is accepted (at most RunModel::TTL).
        if (! array_key_exists('min_seconds', $scoring)) {
            return;
        }
        $minSeconds = $scoring['min_seconds'];
        if ($hasLaunch) {
            $errors[] = 'scoring.min_seconds: not allowed with launch';
        } elseif (! is_int($minSeconds) || $minSeconds < 0 || $minSeconds > RunModel::TTL) {
            $errors[] = 'scoring.min_seconds: must be an integer from 0 to '.RunModel::TTL;
        }
    }

    private function validateScoringModes(array &$errors, mixed $modes): void
    {
        if (! is_array($modes) || ! array_is_list($modes) || $modes === []) {
            $errors[] = 'scoring.modes: must be a non-empty list';
            return;
        }

        $seen = [];
        foreach ($modes as $i => $mode) {
            $field = 'scoring.modes.'.$i;
            if (! is_array($mode) || array_is_list($mode)) {
                $errors[] = $field.': must be an object';
                continue;
            }
            $id = $mode['id'] ?? null;
            if (! is_string($id) || ! preg_match('/'.self::SCORING_MODE_ID_PATTERN.'/D', $id)) {
                $errors[] = $field.'.id: must match '.self::SCORING_MODE_ID_PATTERN;
            } elseif (isset($seen[$id])) {
                $errors[] = $field.'.id: must be unique';
            } else {
                $seen[$id] = true;
            }
            $this->requireString($errors, $mode, 'label', 24, $field.'.');
        }
    }

    private function validateFiles(array &$errors, mixed $files): void
    {
        if (! is_array($files) || ! array_is_list($files)) {
            $errors[] = 'files: must be a list';
            return;
        }
        foreach ($files as $i => $slot) {
            $prefix = 'files.'.$i.'.';
            if (! is_array($slot)) {
                $errors[] = 'files.'.$i.': must be an object';
                continue;
            }
            if (! is_string($slot['id'] ?? null) || ! preg_match(self::SLUG_PATTERN, $slot['id'])) {
                $errors[] = $prefix.'id: must match ^[a-z][a-z0-9-]{1,31}$';
            }
            $this->requireString($errors, $slot, 'label', null, $prefix);
            $accept = $slot['accept'] ?? null;
            if (! is_array($accept) || ! array_is_list($accept) || $accept === []
                || array_filter($accept, fn ($ext) => ! is_string($ext) || ! preg_match('/^\.[A-Za-z0-9]+$/', $ext))) {
                $errors[] = $prefix.'accept: must be a non-empty list of extensions like .wad';
            }
            if (! is_bool($slot['required'] ?? null)) {
                $errors[] = $prefix.'required: must be true or false';
            }
        }
    }
}
