<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require __DIR__.'/bootstrap-consumer.php';

$package = getcwd().'/vendor/wtroiano/provider-events';
$files = [
    $package.'/README.md',
    ...glob($package.'/docs/*.md'),
    ...glob($package.'/resources/boost/skills/*/SKILL.md'),
    ...glob($package.'/resources/boost/skills/*/references/*.md'),
];
foreach ($files as $file) {
    $markdown = file_get_contents($file);
    preg_match_all('/\]\((?!https?:)([^)]+)\)/', $markdown, $links);
    foreach ($links[1] as $link) {
        [$path, $anchor] = array_pad(explode('#', $link, 2), 2, null);
        $target = $path === '' ? $file : dirname($file).'/'.$path;
        if (! is_file($target)) {
            throw new RuntimeException("Broken link in $file to $link");
        }
        if ($anchor !== null) {
            preg_match_all('/^#+ (.+)$/m', file_get_contents($target), $titles);
            $anchors = array_map(static fn (string $title): string => str_replace(' ', '-', strtolower($title)), $titles[1]);
            if (! in_array($anchor, $anchors, true)) {
                throw new RuntimeException("Broken anchor in $file to $link");
            }
        }
    }
    preg_match_all('/```php\n(.*?)\n```/s', $markdown, $blocks);
    foreach ($blocks[1] as $block) {
        if (str_starts_with($block, 'public function')) {
            $block = "class Example {\n".$block."\n}";
        }
        token_get_all("<?php\n".$block, TOKEN_PARSE);
    }
}

if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
    throw new RuntimeException('The documentation example requires an isolated in-memory database.');
}
if (Artisan::call('migrate', ['--force' => true]) !== 0) {
    throw new RuntimeException(Artisan::output());
}
if (! preg_match('/```php\n(.*?)\n```/s', file_get_contents($package.'/docs/testing.md'), $example)) {
    throw new RuntimeException('Missing callback example');
}
$script = tempnam(sys_get_temp_dir(), 'provider-example-');
try {
    file_put_contents($script, "<?php\n".$example[1]);
    require $script;
} finally {
    unlink($script);
}
echo "Installed documentation links, snippets and callback example verified\n";
