<?php
/**
 * Route integrity check for the earthquake_notify Nextcloud app.
 *
 * Nextcloud resolves a route's controller and action from the route `name` alone
 * (see OC\AppFramework\Routing\RouteConfig::processRoute — it splits the name on '#'
 * and ignores the 'controller'/'action' keys in the route array). A route whose name
 * does not match a real public method therefore fails at dispatch time, not at
 * registration time, which makes the bug easy to miss.
 *
 * This script parses appinfo/routes.php, applies the same name -> Controller::method
 * transformation Nextcloud uses, and reports any route that cannot resolve.
 *
 * Usage:  php tools/check_routes.php
 * Exit:   0 = all routes resolve, 1 = at least one broken route
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$routesFile = $root . '/appinfo/routes.php';
$controllerDir = $root . '/lib/Controller';

/** Mirrors RouteConfig::underScoreToCamelCase(). */
function underscoreToCamelCase(string $str): string
{
    return preg_replace_callback('/_[a-z]?/', static function (array $m): string {
        return strtoupper(ltrim($m[0], '_'));
    }, $str);
}

/** Mirrors RouteConfig::buildControllerName(). */
function buildControllerName(string $controller): string
{
    return underscoreToCamelCase(ucfirst($controller)) . 'Controller';
}

/** Mirrors RouteConfig::buildActionName(). */
function buildActionName(string $action): string
{
    return underscoreToCamelCase($action);
}

if (!is_file($routesFile)) {
    fwrite(STDERR, "routes.php not found at {$routesFile}\n");
    exit(1);
}

$routes = require $routesFile;
$definitions = $routes['routes'] ?? [];

// Collect public methods per controller class.
$methodsByController = [];
foreach (glob($controllerDir . '/*.php') ?: [] as $file) {
    $className = basename($file, '.php');
    $source = file_get_contents($file) ?: '';
    preg_match_all('/public\s+function\s+([A-Za-z0-9_]+)/', $source, $m);
    $methodsByController[$className] = array_flip($m[1]);
}

$broken = 0;
$total = 0;

printf("%-38s %-46s %s\n", 'route name', 'resolves to', 'status');
echo str_repeat('-', 96), "\n";

foreach ($definitions as $route) {
    $name = $route['name'] ?? '';
    $total++;

    if (substr_count($name, '#') !== 1) {
        printf("%-38s %-46s %s\n", $name, '(invalid name)', 'BROKEN');
        $broken++;
        continue;
    }

    [$controller, $action] = explode('#', $name, 2);
    $controllerName = buildControllerName($controller);
    $actionName = buildActionName($action);
    $target = $controllerName . '::' . $actionName;

    $ok = isset($methodsByController[$controllerName][$actionName]);
    if (!$ok) {
        $broken++;
    }

    printf("%-38s %-46s %s\n", $name, $target, $ok ? 'ok' : 'BROKEN');
}

echo "\n";
printf("total routes: %d   broken: %d\n", $total, $broken);

if ($broken > 0) {
    echo "\nFix: rename the route so that the part before '#' maps to an existing\n";
    echo "Controller class and the part after '#' maps to an existing public method.\n";
    exit(1);
}

exit(0);
