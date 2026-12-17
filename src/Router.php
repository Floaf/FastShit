<?php

declare(strict_types=1);

namespace FastShit;

use FastShit\HttpStatuses\HttpStatus;
use FastShit\HttpStatuses\HttpStatus404;
use FastShit\HttpStatuses\HttpStatus500;
use Exception;
use ReflectionClass;
use ReflectionMethod;

/**
 * Finds the controller and the action for a path: /password/reset/ is Controllers\Password\Reset\Index's IndexAction,
 * /oauth2/token is Controllers\Oauth2\Index's TokenCustomAction (the method's name in any case: tokenCustomAction),
 * and a path under a controller that has a RelativeAction, such as /site-icons/a-client/, is that action with the rest
 * as its relative path.
 *
 * Every action has exactly one path. Whatever protects a path in front of PHP, a rate limit in a firewall or an
 * Apache <Location>, then protects the action, and no other spelling walks around it:
 * - A segment that chooses a class or a method is in its one canonical form: lowercase ascii letters and digits, with
 *   single hyphens between them (two-factor for TwoFactor, end-session for endSession). The class and the method must
 *   be named exactly that, so that /passwordreset/ does not reach PasswordReset just because PHP compares class and
 *   method names without regard to case.
 * - A segment that is not canonical chooses nothing. It, and everything after it, can only be the relative path of a
 *   RelativeAction further up, which is where ids and file names go.
 * - An empty segment, as in //login/ or /password//reset/, is sent with a redirect to the path without it, never run.
 * - A path of more than MAX_SEGMENTS segments is not found, so that looking for a controller stays cheap.
 *
 * The router does not look at the http method: every action checks it itself.
 */
class Router
{
    private const int MAX_SEGMENTS = 32;
    private const string CUSTOM_ACTION = 'CustomAction';

    protected string $controllerNamespace;
    protected string $controllerName;
    protected Request $request;
    protected bool $devEnvironment = false;

    /** @var array<int, class-string<HttpStatus>> */
    protected array $HttpStatusClasses = [
        404 => HttpStatus404::class,
        500 => HttpStatus500::class
    ];

    public function __construct(string $controllerNamespace, string $controllerName, Request $request, bool $devEnvironment = false)
    {
        $this->controllerNamespace = $controllerNamespace;
        $this->controllerName = $controllerName;
        $this->request = $request;

        $this->devEnvironment = $devEnvironment;
    }

    /** @param class-string<HttpStatus> $class */
    public function SetHttpStatusClass(int $httpStatus, string $class): void
    {
        $this->HttpStatusClasses[$httpStatus] = $class;
    }

    public function HandleRequest(string $uri): void
    {
        $testedClasses = [];

        try {
            $uriParts = self::SplitOnQueryString($uri);
            $path = $uriParts->path !== '' ? $uriParts->path : '/';
            $endsWithSlash = str_ends_with($path, '/');
            $segments = array_values(array_filter(explode('/', $path), static fn(string $segment): bool => $segment !== ''));

            // Sent to the path without its empty segments rather than run as that path. The path built here always
            // starts with exactly one slash, so it cannot be a protocol-relative url such as //evil.com.
            $normalizedPath = '/' . implode('/', $segments) . ($segments !== [] && $endsWithSlash ? '/' : '');
            if ($normalizedPath !== $path) {
                $this->Redirect($normalizedPath, $uriParts->queryString);
                return;
            }

            if (count($segments) > self::MAX_SEGMENTS) {
                throw new ($this->GetStatusClassName(404))($this->request);
            }

            // Only the canonical segments from the start can choose a controller or a method
            $canonicalCount = 0;
            while ($canonicalCount < count($segments) && self::IsCanonicalSegment($segments[$canonicalCount])) {
                $canonicalCount++;
            }

            // A method, when the whole path is canonical and does not end with a slash: the last segment names a
            // custom action of the controller the segments before it name
            if (!$endsWithSlash && $segments !== [] && $canonicalCount === count($segments)) {
                $methodSegment = $segments[count($segments) - 1];
                $controllerClass = $this->GetControllerClass(array_slice($segments, 0, -1));
                $methodAction = self::ToStudlyCaps($methodSegment) . self::CUSTOM_ACTION;

                if (self::IsExactClass($controllerClass) && self::IsExactCustomAction($controllerClass, $methodAction, $methodSegment)) {
                    $baseUrl = self::GetUrlPath(array_slice($segments, 0, -1)) . $methodSegment;
                    $class = new $controllerClass($this->request, $baseUrl);
                    $class->$methodAction(); // @phpstan-ignore method.dynamicName
                    return;
                }

                $testedClasses[] = $controllerClass . '->' . $methodAction;
            }

            // A controller, beginning with the most accurate: the whole path's IndexAction, then the RelativeAction of
            // each shorter canonical prefix
            for ($length = $canonicalCount; $length >= 0; $length--) {
                $prefix = array_slice($segments, 0, $length);
                $controllerClass = $this->GetControllerClass($prefix);
                $methodAction = ($length === count($segments) ? 'IndexAction' : 'RelativeAction');

                if (self::IsExactClass($controllerClass) && method_exists($controllerClass, $methodAction)) {
                    if (!$endsWithSlash) {
                        $this->Redirect($path . '/', $uriParts->queryString);
                        return;
                    }

                    $urlPath = self::GetUrlPath($prefix);
                    $class = new $controllerClass($this->request, $urlPath);
                    $relativePath = substr($path, strlen($urlPath));
                    /**
                     * @phpstan-ignore method.dynamicName, method.notFound, method.notFound
                     */
                    $class->$methodAction($relativePath);
                    return;
                }

                $testedClasses[] = $controllerClass . '->' . $methodAction;
            }

            throw new ($this->GetStatusClassName(404))($this->request);
        } catch (HttpStatus $ex) {
            $debugInfo = null;

            if ($this->devEnvironment) {
                $debugInfo = "\n\nTested classes:\n";
                $debugInfo .= implode("\n", $testedClasses);
            }

            $ex->OutputResponse($debugInfo);
        } catch (\Throwable $ex) {
            // The 500 page hides the cause from the visitor, so record it here: error_log always, and the
            // ErrorReporter sink when one is registered
            ErrorReporter::ReportThrowable($ex);

            $debugInfo = null;

            if ($this->devEnvironment) {
                $debugInfo = "\n\n" . $ex::class . ': ' . $ex->getMessage() . ' in ' . $ex->getFile() . ':' . $ex->getLine()
                    . "\n\n" . $ex->getTraceAsString();
            }

            $status = new ($this->GetStatusClassName(500))($this->request);
            $status->OutputResponse($debugInfo);
        }
    }

    /**
     * Lowercase ascii letters and digits, with single hyphens between them: the one way a class or a method is written
     * in a path.
     */
    public static function IsCanonicalSegment(string $segment): bool
    {
        return $segment !== ''
            && strspn($segment, 'abcdefghijklmnopqrstuvwxyz0123456789-') === strlen($segment)
            && $segment[0] !== '-'
            && $segment[strlen($segment) - 1] !== '-'
            && !str_contains($segment, '--');
    }

    /** @return class-string<HttpStatus> */
    private function GetStatusClassName(int $statusCode): string
    {
        return $this->HttpStatusClasses[$statusCode] ?? throw new Exception('No status class defined for status code ' . $statusCode);
    }

    /** @param list<string> $segments canonical */
    private function GetControllerClass(array $segments): string
    {
        $namespace = '';
        foreach ($segments as $segment) {
            $namespace .= self::ToStudlyCaps($segment) . '\\';
        }

        return $this->controllerNamespace . $namespace . $this->controllerName;
    }

    /**
     * The class exists under exactly this name. PHP finds a class whatever the case of its name, and on a file system
     * that ignores case the autoloader finds its file too, so without this /passwordreset/ would reach PasswordReset.
     */
    private static function IsExactClass(string $class): bool
    {
        return class_exists($class) && (new ReflectionClass($class))->getName() === ltrim($class, '\\');
    }

    /**
     * The custom action exists, and its own name, written as a path, is the segment: getData and GetData are both
     * get-data, and getdata is not. PHP finds a method whatever the case of its name.
     */
    private static function IsExactCustomAction(string $class, string $method, string $segment): bool
    {
        if (!method_exists($class, $method)) {
            return false;
        }

        $name = (new ReflectionMethod($class, $method))->getName();

        return self::ToSegment(substr($name, 0, -strlen(self::CUSTOM_ACTION))) === $segment;
    }

    /** @param list<string> $segments */
    private static function GetUrlPath(array $segments): string
    {
        return '/' . implode('', array_map(static fn(string $segment): string => $segment . '/', $segments));
    }

    private function Redirect(string $path, ?string $queryString): void
    {
        header('Location: ' . $path . ($queryString !== null ? '?' . $queryString : ''), true, ($this->devEnvironment ? 302 : 301));
    }

    private static function SplitOnQueryString(string $url): SplitOnQueryStringResult
    {
        $queryString = null;

        $segments = explode('?', $url, 2);
        $path = $segments[0];
        if (count($segments) === 2) {
            $queryString = $segments[1];
        }

        return new SplitOnQueryStringResult(
            $path,
            $queryString
        );
    }

    /** two-factor is TwoFactor */
    private static function ToStudlyCaps(string $segment): string
    {
        return str_replace('-', '', ucwords($segment, '-'));
    }

    /** TwoFactor and twoFactor are two-factor */
    private static function ToSegment(string $name): string
    {
        return strtolower((string)preg_replace('/(?<!^)[A-Z]/', '-$0', $name));
    }
}

readonly class SplitOnQueryStringResult
{
    public string $path;
    public ?string $queryString;

    public function __construct(string $path, ?string $queryString) {
        $this->path = $path;
        $this->queryString = $queryString;
    }
}
