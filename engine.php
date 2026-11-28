<?php
/**
 * Simple Website Generator
 * Routes requests to HTML files in the content directory
 */

// Define project root directory (where .env file is located)
define('ROOT_DIR', dirname(__DIR__));

// Load Composer autoloader if it exists
if (file_exists(ROOT_DIR . '/vendor/autoload.php')) {
    require_once ROOT_DIR . '/vendor/autoload.php';
}

/**
 * Load and parse .env file into $_ENV
 * @param string $envPath Path to the .env file
 * @return void
 */
if (!function_exists('loadEnvFile')) {
    function loadEnvFile($envPath)
    {
        if (!file_exists($envPath)) {
            return; // Silently return if file doesn't exist
        }
        
        $lines = @file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        
        if ($lines === false) {
            return; // Silently return if file can't be read
        }
        
        foreach ($lines as $lineNumber => $line) {
            $line = trim($line);
            
            // Skip comments and empty lines
            if (empty($line) || $line[0] === '#') {
                continue;
            }
            
            // Check if line contains '='
            if (strpos($line, '=') === false) {
                trigger_error(
                    "Parse error in .env file at line " . ($lineNumber + 1) . ": Missing '=' separator",
                    E_USER_WARNING
                );
                continue;
            }
            
            // Parse key=value pairs
            list($key, $value) = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);
            
            // Validate key (must not be empty and should be valid variable name)
            if (empty($key)) {
                trigger_error(
                    "Parse error in .env file at line " . ($lineNumber + 1) . ": Empty variable name",
                    E_USER_WARNING
                );
                continue;
            }
            
            // Remove quotes if present
            if (strlen($value) > 1) {
                if (($value[0] === '"' && $value[strlen($value) - 1] === '"') ||
                    ($value[0] === "'" && $value[strlen($value) - 1] === "'")) {
                    $value = substr($value, 1, -1);
                }
            }
            
            // Set in $_ENV
            $_ENV[$key] = $value;
            
            // Optionally also set in $_SERVER and putenv for compatibility
            $_SERVER[$key] = $value;
            putenv("$key=$value");
        }
    }
}

// Load main .env file
loadEnvFile(dirname(__DIR__) . '/.env');

/**
 * ==========================================================================
 * Internationalisation
 * --------------------------------------------------------------------------
 * Configuration lives in .env:
 *
 *   LOCALES=en,de,fr      Comma separated list, the FIRST one is the default
 *   LOCALE_REDIRECT=true  Optional, send "/" to the visitor's preferred language
 *
 * Two mechanisms, used for different things:
 *
 *   1. Localised files  - views/de/about.html shadows views/about.html.
 *                         Use this for page content and prose. A missing file
 *                         falls back to the default language automatically.
 *   2. Dictionary       - lang/de.php returns ['Read more' => 'Weiterlesen'].
 *                         Use this for chrome: buttons, labels, form errors,
 *                         flash messages. Available as __() in actions and
 *                         <!--t:Read more--> in views.
 *
 * Rule of thumb: a string that appears on three or more pages belongs in the
 * dictionary, page specific prose belongs in a localised file.
 *
 * When LOCALES is not set every function below is a no-op and the engine
 * behaves exactly as it did before i18n existed.
 * ==========================================================================
 */

/**
 * List of configured locales, the first one being the default
 * @return array
 */
if (!function_exists('availableLocales')) {
    function availableLocales()
    {
        static $locales = null;

        if ($locales !== null) {
            return $locales;
        }

        $locales = [];

        if (empty($_ENV['LOCALES'])) {
            return $locales;
        }

        foreach (explode(',', $_ENV['LOCALES']) as $locale) {
            $locale = trim($locale);

            // Accept "de" and "pt-BR" style codes only, anything else is a
            // configuration mistake and must never reach the filesystem
            if (preg_match('/^[a-z]{2}(?:-[A-Za-z]{2})?$/', $locale)) {
                $locales[] = $locale;
            } else if ($locale !== '') {
                trigger_error("Invalid locale in LOCALES: {$locale}", E_USER_WARNING);
            }
        }

        return $locales;
    }
}

/**
 * The default locale, i.e. the language the untranslated source files are in
 * @return string
 */
if (!function_exists('defaultLocale')) {
    function defaultLocale()
    {
        $locales = availableLocales();

        return empty($locales) ? '' : $locales[0];
    }
}

/**
 * The locale being served for the current request
 * @return string
 */
if (!function_exists('currentLocale')) {
    function currentLocale()
    {
        if (!empty($_ENV['LOCALE']) && in_array($_ENV['LOCALE'], availableLocales(), true)) {
            return $_ENV['LOCALE'];
        }

        return defaultLocale();
    }
}

/**
 * Find the directory a localisable path is rooted at
 *
 * Localisation happens directly below a views/ or layouts/ directory, either in
 * the project or in a plugin, so:
 *   /project/views/about.html      -> /project/views
 *   /project/layouts/default.html  -> /project/layouts
 *   /project/blog/views/post.html  -> /project/blog/views
 *
 * @param string $fullPath
 * @return string|null Null when the path is not localisable
 */
if (!function_exists('localeRootOf')) {
    function localeRootOf($fullPath)
    {
        $projectRoot = dirname(dirname(__FILE__));

        if (strpos($fullPath, $projectRoot . '/') !== 0) {
            return null;
        }

        $relative = substr($fullPath, strlen($projectRoot));

        if (preg_match('#^(/(?:[^/]+/)?(?:views|layouts))/#', $relative, $matches)) {
            return $projectRoot . $matches[1];
        }

        return null;
    }
}

/**
 * Resolve a file path to its translated variant when one exists
 *
 * Given /project/views/about.html and the locale "de" this returns
 * /project/views/de/about.html if that file exists, otherwise it returns the
 * original path so the default language is served instead.
 *
 * The function is idempotent: a path that already carries a locale segment is
 * normalised first, which is what makes relative includes resolve correctly
 * from inside an already translated file.
 *
 * @param string $fullPath
 * @return string
 */
if (!function_exists('resolveLocalized')) {
    function resolveLocalized($fullPath)
    {
        $locales = availableLocales();

        if (empty($locales)) {
            return $fullPath;
        }

        $root = localeRootOf($fullPath);

        if ($root === null) {
            return $fullPath;
        }

        $relative = substr($fullPath, strlen($root));

        // Drop a locale segment that is already present, so the path below is
        // always expressed in terms of the default language
        $pattern = '#^/(' . implode('|', array_map('preg_quote', $locales)) . ')(?=/)#';
        $relative = preg_replace($pattern, '', $relative);

        $locale = currentLocale();

        if ($locale === defaultLocale()) {
            return $root . $relative;
        }

        $translated = $root . '/' . $locale . $relative;

        if (file_exists($translated) && is_file($translated)) {
            return $translated;
        }

        return $root . $relative;
    }
}

/**
 * Load the dictionary for a locale
 *
 * Reads lang/{locale}.php from the project and, when a plugin is serving the
 * request, from the plugin as well. Project strings override plugin strings.
 *
 * @param string|null $locale Defaults to the current locale
 * @return array
 */
if (!function_exists('loadTranslations')) {
    function loadTranslations($locale = null)
    {
        static $cache = [];

        $locale = $locale !== null ? $locale : currentLocale();

        if (empty($locale)) {
            return [];
        }

        $plugin = isset($_ENV['PLUGIN']) ? $_ENV['PLUGIN'] : '';
        $cacheKey = $plugin . '|' . $locale;

        if (isset($cache[$cacheKey])) {
            return $cache[$cacheKey];
        }

        $projectRoot = dirname(dirname(__FILE__));
        $strings = [];

        // Plugin dictionary first so the project can override individual strings
        if ($plugin !== '' && preg_match('/^[a-zA-Z0-9_-]+$/', $plugin)) {
            $pluginFile = $projectRoot . '/' . $plugin . '/lang/' . $locale . '.php';

            if (file_exists($pluginFile) && is_file($pluginFile)) {
                $loaded = require $pluginFile;

                if (is_array($loaded)) {
                    $strings = $loaded;
                }
            }
        }

        $projectFile = $projectRoot . '/lang/' . $locale . '.php';

        if (file_exists($projectFile) && is_file($projectFile)) {
            $loaded = require $projectFile;

            if (is_array($loaded)) {
                $strings = array_merge($strings, $loaded);
            }
        }

        $cache[$cacheKey] = $strings;

        return $strings;
    }
}

/**
 * Translate a string
 *
 * The source text is the lookup key, so an untranslated string renders as
 * written instead of leaking a key name onto the page.
 *
 * Placeholders are written as {name} and are HTML escaped on substitution:
 *   __('Showing {count} results', ['count' => 42])
 *
 * @param string $text
 * @param array $vars
 * @return string
 */
if (!function_exists('__')) {
    function __($text, $vars = [])
    {
        $strings = loadTranslations();
        $translated = isset($strings[$text]) ? $strings[$text] : $text;

        if (!empty($vars)) {
            $replacements = [];

            foreach ($vars as $key => $value) {
                if (is_scalar($value)) {
                    $replacements['{' . $key . '}'] = htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
                }
            }

            $translated = strtr($translated, $replacements);
        }

        return $translated;
    }
}

/**
 * Build a URL for a route in a given locale
 *
 * The default locale is served without a prefix so existing URLs never move.
 *
 * @param string $route Route without leading slash, e.g. "about" or "index"
 * @param string $locale
 * @return string
 */
if (!function_exists('localeUrl')) {
    function localeUrl($route, $locale)
    {
        $route = ltrim($route, '/');

        // "index" is the implicit document of a directory, not a path segment
        if ($route === 'index') {
            $route = '';
        } else if (substr($route, -6) === '/index') {
            $route = substr($route, 0, -5);
        }

        $prefix = ($locale === defaultLocale()) ? '' : '/' . $locale;

        return $prefix . '/' . $route;
    }
}

/**
 * Pick the best locale for a visitor from their Accept-Language header
 *
 * @return string
 */
if (!function_exists('detectPreferredLocale')) {
    function detectPreferredLocale()
    {
        $locales = availableLocales();

        if (empty($locales)) {
            return '';
        }

        // An explicit choice made earlier in the session always wins
        if (!empty($_SESSION['locale']) && in_array($_SESSION['locale'], $locales, true)) {
            return $_SESSION['locale'];
        }

        if (empty($_SERVER['HTTP_ACCEPT_LANGUAGE'])) {
            return defaultLocale();
        }

        $preferences = [];

        foreach (explode(',', $_SERVER['HTTP_ACCEPT_LANGUAGE']) as $entry) {
            $parts = explode(';q=', trim($entry));
            $tag = strtolower(trim($parts[0]));
            $quality = isset($parts[1]) ? (float) $parts[1] : 1.0;

            if ($tag !== '') {
                $preferences[$tag] = $quality;
            }
        }

        arsort($preferences);

        foreach (array_keys($preferences) as $tag) {
            foreach ($locales as $locale) {
                // Match "de-DE" against both "de-DE" and "de"
                if ($tag === strtolower($locale) || strtok($tag, '-') === strtok(strtolower($locale), '-')) {
                    return $locale;
                }
            }
        }

        return defaultLocale();
    }
}

/**
 * A plugin name is a single directory name, never a path
 *
 * @param string $name
 * @return bool
 */
if (!function_exists('isValidPluginName')) {
    function isValidPluginName($name)
    {
        return (bool) preg_match('/^[a-zA-Z0-9_-]+$/', $name);
    }
}

/**
 * Confirm that an include resolves to a file the templates are allowed to read
 *
 * Includes are written by hand but the directive is re-scanned after data has
 * been interpolated, so the path must be treated as untrusted. Concatenating
 * "/../" onto the views directory otherwise walks out of it and reads .env,
 * so containment is checked on the canonical path rather than on the string.
 *
 * A readable file lives under a views/ or layouts/ directory, either in the
 * project or one level down in a plugin - the same shape localeRootOf() uses.
 *
 * @param string $fullPath
 * @param string $projectRoot
 * @return string|null The canonical path, or null when it is out of bounds
 */
if (!function_exists('resolveIncludePath')) {
    function resolveIncludePath($fullPath, $projectRoot)
    {
        $real = realpath($fullPath);
        $root = realpath($projectRoot);

        if ($real === false || $root === false || !is_file($real)) {
            return null;
        }

        if (strpos($real, $root . '/') !== 0) {
            return null;
        }

        $relative = substr($real, strlen($root));

        if (!preg_match('#^/(?:[^/]+/)?(?:views|layouts)/#', $relative)) {
            return null;
        }

        return $real;
    }
}

/**
 * Parse include parameters from string
 * Supports: 'key'=>'value','key2'=>'value2'
 * Supports: 'key'=>123 (numeric values without quotes)
 *
 * Lives at top level so shortcode processors defined outside process() —
 * such as processTranslations() — can share it.
 */
if (!function_exists('parseIncludeParams')) {
    function parseIncludeParams($paramsString)
    {
        $params = [];

        // Pattern to match key=>value pairs with support for:
        // 1. Quoted values: 'key'=>'value' or "key"=>"value"
        // 2. Numeric values: 'key'=>123 or 'key'=>45.67
        preg_match_all('/[\'"]([^\'"]+)[\'"]\s*=>\s*(?:[\'"]([^\'"]*)[\'"]|([\d.]+))/', $paramsString, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $key = $match[1];
            // Check if it's a quoted value (group 2) or numeric value (group 3)
            if (isset($match[3]) && $match[3] !== '') {
                // Numeric value without quotes
                $value = $match[3];
                // Convert to int or float as appropriate
                $params[$key] = strpos($value, '.') !== false ? (float) $value : (int) $value;
            } else {
                // Quoted string value
                $value = $match[2];
                $params[$key] = $value;
            }
        }

        return $params;
    }
}

/**
 * This is the main logic of the engine
 * @return void
 */
if (!function_exists('process')) {
    function process($projectRoot = null)
    {
        // Left null, every path below would resolve from the filesystem root
        // (/views, /actions) instead of from the project
        if ($projectRoot === null) {
            $projectRoot = ROOT_DIR;
        }

        header('Content-Type: text/html; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: strict-origin-when-cross-origin');

        // A content policy is too site specific to have a useful default, so it
        // is opt-in: set CSP in .env to send one
        if (!empty($_ENV['CSP'])) {
            header('Content-Security-Policy: ' . $_ENV['CSP']);
        }
        /**
         * Execute action class method based on HTTP request method
         */
        function executeAction($path, $actionsDir)
        {
            // Build the action file path
            $actionFile = $actionsDir . '/' . $path . '.php';

            // Check if action file exists
            if (!file_exists($actionFile) || !is_file($actionFile)) {
                return []; // No action file, return empty data
            }

            // Include the action file
            require_once $actionFile;

            // Build the class name from path (e.g., "contact" -> "Contact")
            $className = basename($path);
            $className = str_replace(['-', '_'], ' ', $className);
            $className = ucwords($className);
            $className = str_replace(' ', '', $className);

            // Check if class exists. Autoloading is off: the class has to come
            // from the action file just required, not from an unrelated vendor
            // class that happens to share the name.
            if (!class_exists($className, false)) {
                return []; // Class not found, return empty data
            }

            // Instantiate the action class
            $action = new $className();

            // Get the request method and build the method name. An HTTP method
            // token may legally contain "_", so an unrestricted verb would
            // dispatch to things like __construct - only real verbs are routed.
            $knownMethods = ['get', 'post', 'put', 'patch', 'delete', 'head', 'options'];
            $requestMethod = isset($_SERVER['REQUEST_METHOD']) ? strtolower($_SERVER['REQUEST_METHOD']) : '';
            $methodName = in_array($requestMethod, $knownMethods, true) ? $requestMethod : null;

            // Execute the action method if it exists
            if ($methodName !== null && method_exists($action, $methodName)) {
                $result = $action->$methodName();
                // If result is an array, return it; otherwise return empty array
                return is_array($result) ? $result : [];
            }

            // If specific method doesn't exist, try the all() method as fallback
            if (method_exists($action, 'all')) {
                $result = $action->all();
                // If result is an array, return it; otherwise return empty array
                return is_array($result) ? $result : [];
            }

            return [];
        }

        /**
         * Serve a file with appropriate headers
         */
        function serveFile($filePath, $actionData = [], $pluginName = null)
        {
            // Read the file content
            $content = file_get_contents($filePath);

            // Make the locale available to templates as $locale. Action data
            // wins, so an action can still override it deliberately.
            if (availableLocales()) {
                $actionData = array_merge(['locale' => currentLocale()], $actionData);
            }

            // Process includes (without data context - top level)
            $content = processIncludes($content, dirname($filePath), $actionData, $pluginName);

            // Every shortcode is expanded after includes, so that it works in an
            // included file, but before data is interpolated. A value rendered
            // through the raw <!--($var)--> form is emitted verbatim, so running
            // these afterwards would let a reflected <!--csrf_token--> print the
            // visitor's session token. Layouts expand their own, in processLayout.
            $content = processCsrfTokens($content);
            $content = processFlashMessages($content);
            $content = processDateShortcodes($content);
            $content = processPaginationShortcode($content, $actionData);
            $content = processTranslations($content);
            $content = processLocaleShortcodes($content);

            // Process template variables and loops
            $content = processTemplate($content, $actionData);

            // Process layout (after everything else is rendered)
            $content = processLayout($content, $actionData, $pluginName);

            return $content;
        }

        /**
         * Process layout directive
         * Supports: <!--layout:/default.html--> at the top of the file
         * Supports: <!--layout:/default.html ['key'=>'value','key2'=>'value2']--> with parameters
         * Supports: <!--layout:/blog/blog.html--> for plugin layouts
         * Layout file should contain <!--layout-content--> placeholder
         * Layout path is relative to layouts/ directory
         * Layout parameters are defaults that can be overwritten by action data
         */
        function processLayout($content, $actionData = [], $pluginName = null)
        {
            // Pattern to match layout directive at the beginning of content
            // Matches: <!--layout:/path/to/layout.html--> or <!--layout:/path ['params']-->
            $pattern = '/^\s*<!--\s*layout:\s*([^\s\[]+)(?:\s*\[([^\]]+)\])?\s*-->\s*\n?/i';
            
            if (preg_match($pattern, $content, $matches)) {
                $layoutPath = trim($matches[1]);
                $paramsString = isset($matches[2]) ? trim($matches[2]) : '';
                
                // Parse layout parameters if provided
                $layoutParams = [];
                if (!empty($paramsString)) {
                    $layoutParams = parseIncludeParams($paramsString);
                }
                
                // Merge layout params with action data (action data overwrites layout params)
                $mergedData = array_merge($layoutParams, $actionData);
                
                // Remove the layout directive from content
                $viewContent = preg_replace($pattern, '', $content, 1);
                
                $projectRoot = dirname(dirname(__FILE__));
                
                // Check if layout path references a plugin (e.g., /blog/blog.html)
                $pathParts = explode('/', ltrim($layoutPath, '/'));
                $firstSegment = $pathParts[0];
                
                // Check if first segment is a plugin directory with layouts
                if (is_dir($projectRoot . '/' . $firstSegment . '/layouts') && count($pathParts) > 1) {
                    // Plugin layout path: /pluginname/layout.html -> /pluginname/layouts/layout.html
                    $pluginLayoutsDir = $projectRoot . '/' . $firstSegment . '/layouts';
                    $remainingPath = '/' . implode('/', array_slice($pathParts, 1));
                    $fullLayoutPath = resolveLocalized($pluginLayoutsDir . $remainingPath);

                    if (file_exists($fullLayoutPath) && is_file($fullLayoutPath)) {
                        // Read the plugin layout file
                        $layoutContent = file_get_contents($fullLayoutPath);
                        
                        // Process includes in the layout
                        $layoutContent = processIncludes($layoutContent, dirname($fullLayoutPath), $mergedData, $firstSegment);

                        // The navigation, the <html lang> attribute and the
                        // hreflang tags live here, so the layout expands its own
                        // translations - before any data reaches it
                        $layoutContent = processTranslations($layoutContent);
                        $layoutContent = processLocaleShortcodes($layoutContent);

                        // Process template variables, if statements, etc. in the layout
                        $layoutContent = processIfStatements($layoutContent, $mergedData);
                        $layoutContent = processVariables($layoutContent, $mergedData);
                        
                        // Replace the <!--layout-content--> placeholder with the view content
                        $finalContent = str_replace('<!--layout-content-->', $viewContent, $layoutContent);
                        
                        return $finalContent;
                    }
                    
                    // Plugin layout not found, return error
                    return "<!-- Layout not found: {$layoutPath} -->\n" . $content;
                }
                
                // Not a plugin layout, check main layouts directory
                $layoutsDir = $projectRoot . '/layouts';
                $fullLayoutPath = resolveLocalized($layoutsDir . $layoutPath);

                // Check if layout file exists in main layouts directory
                if (file_exists($fullLayoutPath) && is_file($fullLayoutPath)) {
                    // Read the layout file
                    $layoutContent = file_get_contents($fullLayoutPath);
                    
                    // Process includes in the layout
                    $layoutContent = processIncludes($layoutContent, dirname($fullLayoutPath), $mergedData, $pluginName);

                    // The navigation, the <html lang> attribute and the hreflang
                    // tags live here, so the layout expands its own translations
                    // - before any data reaches it
                    $layoutContent = processTranslations($layoutContent);
                    $layoutContent = processLocaleShortcodes($layoutContent);

                    // Process template variables, if statements, etc. in the layout
                    $layoutContent = processIfStatements($layoutContent, $mergedData);
                    $layoutContent = processVariables($layoutContent, $mergedData);
                    
                    // Replace the <!--layout-content--> placeholder with the view content
                    $finalContent = str_replace('<!--layout-content-->', $viewContent, $layoutContent);
                    
                    return $finalContent;
                } else if ($pluginName) {
                    // Check plugin layouts directory as fallback
                    $pluginLayoutsDir = $projectRoot . '/' . $pluginName . '/layouts';
                    $pluginLayoutPath = resolveLocalized($pluginLayoutsDir . $layoutPath);

                    if (file_exists($pluginLayoutPath) && is_file($pluginLayoutPath)) {
                        // Read the plugin layout file
                        $layoutContent = file_get_contents($pluginLayoutPath);
                        
                        // Process includes in the layout
                        $layoutContent = processIncludes($layoutContent, dirname($pluginLayoutPath), $mergedData, $pluginName);

                        // The navigation, the <html lang> attribute and the
                        // hreflang tags live here, so the layout expands its own
                        // translations - before any data reaches it
                        $layoutContent = processTranslations($layoutContent);
                        $layoutContent = processLocaleShortcodes($layoutContent);

                        // Process template variables, if statements, etc. in the layout
                        $layoutContent = processIfStatements($layoutContent, $mergedData);
                        $layoutContent = processVariables($layoutContent, $mergedData);
                        
                        // Replace the <!--layout-content--> placeholder with the view content
                        $finalContent = str_replace('<!--layout-content-->', $viewContent, $layoutContent);
                        
                        return $finalContent;
                    }
                }
                
                // Layout file not found, return original content with comment
                return "<!-- Layout not found: {$layoutPath} -->\n" . $content;
            }
            
            // No layout directive found, return content as-is
            return $content;
        }

        /**
         * Process template variables and foreach loops
         */
        function processTemplate($content, $data = [])
        {
            // First, process foreach loops (which will handle if statements inside them)
            $content = processForeachLoops($content, $data);

            // Then, process any remaining if statements (outside loops)
            $content = processIfStatements($content, $data);

            // Finally, process simple variables
            $content = processVariables($content, $data);

            return $content;
        }

        /**
         * Process if statements in template
         * Supports: <!--if($variable)-->...<!--endif-->
         * Supports: <!--if(!$variable)-->...<!--endif-->
         * Supports: <!--if($array[key])-->...<!--endif-->
         */
        function processIfStatements($content, $data)
        {
            // Pattern to match if statements with negation: <!--if(!$variable)-->
            $pattern = '/<!--\s*if\s*\(\s*!\s*\$(\w+)(?:\[(["\']?)([^\]]+)\2\])?\s*\)\s*-->(.*?)<!--\s*endif\s*-->/is';

            $content = preg_replace_callback($pattern, function ($matches) use ($data) {
                $varName = $matches[1];
                $key = isset($matches[3]) && $matches[3] !== '' ? $matches[3] : null;
                $ifContent = $matches[4];

                $value = null;
                $found = false;

                // Check if it's array access
                if ($key !== null) {
                    // Check if $varName exists and is an array with the key
                    if (isset($data[$varName]) && is_array($data[$varName]) && array_key_exists($key, $data[$varName])) {
                        $value = $data[$varName][$key];
                        $found = true;
                    }
                } else {
                    // Simple variable
                    if (isset($data[$varName])) {
                        $value = $data[$varName];
                        $found = true;
                    }
                }

                // Negation: show content if variable wasn't found OR if value is empty/falsy
                if (!$found) {
                    return $ifContent; // Variable not found, condition !$var is true
                }

                // Variable was found, check if value is empty, null, false, or 0
                if (empty($value) && $value !== '0' && $value !== 0) {
                    return $ifContent;
                }

                return ''; // Condition false, return empty
            }, $content);

            // Pattern to match if statements without negation: <!--if($variable)-->
            $pattern = '/<!--\s*if\s*\(\s*\$(\w+)(?:\[(["\']?)([^\]]+)\2\])?\s*\)\s*-->(.*?)<!--\s*endif\s*-->/is';

            $content = preg_replace_callback($pattern, function ($matches) use ($data) {
                $varName = $matches[1];
                $key = isset($matches[3]) && $matches[3] !== '' ? $matches[3] : null;
                $ifContent = $matches[4];

                $value = null;
                $found = false;

                // Check if it's array access
                if ($key !== null) {
                    // Check if $varName exists and is an array with the key
                    if (isset($data[$varName]) && is_array($data[$varName]) && array_key_exists($key, $data[$varName])) {
                        $value = $data[$varName][$key];
                        $found = true;
                    }
                } else {
                    // Simple variable
                    if (isset($data[$varName])) {
                        $value = $data[$varName];
                        $found = true;
                    }
                }

                // If variable wasn't found, don't show content
                if (!$found) {
                    return '';
                }

                // Show content if value is truthy (not empty, not null, not false)
                // Special case: 0 and "0" are considered truthy for display purposes
                if (!empty($value) || $value === '0' || $value === 0) {
                    return $ifContent;
                }

                return ''; // Condition false, return empty
            }, $content);

            return $content;
        }

        /**
         * Process foreach loops in template
         * Supports: <!--foreach($items as $key=>$value)-->...<!--endforeach-->
         * Also supports: <!--foreach($items as $item)-->...<!--endforeach-->
         */
        function processForeachLoops($content, $data)
        {
            // Pattern to match foreach loops with key=>value
            $pattern = '/<!--\s*foreach\s*\(\s*\$(\w+)\s+as\s+\$(\w+)\s*=>\s*\$(\w+)\s*\)\s*-->(.*?)<!--\s*endforeach\s*-->/is';

            $content = preg_replace_callback($pattern, function ($matches) use ($data) {
                $arrayName = $matches[1];    // e.g., "items"
                $keyVar = $matches[2];       // e.g., "key"
                $valueVar = $matches[3];     // e.g., "value"
                $loopContent = $matches[4];  // Content inside the loop

                // Check if array exists in data
                if (!isset($data[$arrayName]) || !is_array($data[$arrayName])) {
                    return ''; // Array not found, return empty
                }

                $output = '';
                foreach ($data[$arrayName] as $key => $value) {
                    $loopData = $data; // Start with all data
                    $loopData[$keyVar] = $key;
                    $loopData[$valueVar] = $value;

                    // Process this iteration
                    $iterationContent = $loopContent;

                    // Process includes with loop data context
                    $iterationContent = processIncludesInLoop($iterationContent, $loopData);

                    // Process if statements
                    $iterationContent = processIfStatements($iterationContent, $loopData);

                    // Process variables
                    $iterationContent = processVariables($iterationContent, $loopData);

                    $output .= $iterationContent;
                }

                return $output;
            }, $content);

            // Pattern to match foreach loops without key (just value)
            $pattern = '/<!--\s*foreach\s*\(\s*\$(\w+)\s+as\s+\$(\w+)\s*\)\s*-->(.*?)<!--\s*endforeach\s*-->/is';

            $content = preg_replace_callback($pattern, function ($matches) use ($data) {
                $arrayName = $matches[1];    // e.g., "items"
                $valueVar = $matches[2];     // e.g., "item"
                $loopContent = $matches[3];  // Content inside the loop

                // Check if array exists in data
                if (!isset($data[$arrayName]) || !is_array($data[$arrayName])) {
                    return ''; // Array not found, return empty
                }

                $output = '';
                foreach ($data[$arrayName] as $value) {
                    $loopData = $data; // Start with all data
                    $loopData[$valueVar] = $value;

                    // Process this iteration
                    $iterationContent = $loopContent;

                    // Process includes with loop data context
                    $iterationContent = processIncludesInLoop($iterationContent, $loopData);

                    // Process if statements
                    $iterationContent = processIfStatements($iterationContent, $loopData);

                    // Process variables
                    $iterationContent = processVariables($iterationContent, $loopData);

                    $output .= $iterationContent;
                }

                return $output;
            }, $content);

            return $content;
        }

        /**
         * Process simple variables in template
         * Supports: <!--$variable--> (escaped) and <!--($variable)--> (raw/unescaped)
         * Supports: <!--$array[key]--> and <!--$array["key"]-->
         */
        function processVariables($content, $data)
        {
            // Pattern to match environment variables: <!--e("PARAMETER_NAME")--> or <!--e('PARAMETER_NAME')-->
            $content = preg_replace_callback('/<!--\s*e\s*\(\s*(["\'])([^"\']+)\1\s*\)\s*-->/i', function ($matches) {
                $envVarName = $matches[2]; // Environment variable name

                if (isset($_ENV[$envVarName])) {
                    return htmlspecialchars($_ENV[$envVarName], ENT_QUOTES, 'UTF-8');
                }

                return ''; // Environment variable not found
            }, $content);

            // Pattern to match raw (unescaped) array access: <!--($variable[key])--> or <!--($variable["key"])-->
            $content = preg_replace_callback('/<!--\s*\(\s*\$(\w+)\[(["\']?)([^\]]+)\2\]\s*\)\s*-->/i', function ($matches) use ($data) {
                $varName = $matches[1];
                $key = $matches[3]; // Key without quotes

                if (isset($data[$varName]) && is_array($data[$varName]) && isset($data[$varName][$key])) {
                    return $data[$varName][$key]; // Return raw, unescaped value
                }

                return ''; // Variable or key not found
            }, $content);

            // Pattern to match array access: <!--$variable[key]--> or <!--$variable["key"]-->
            $content = preg_replace_callback('/<!--\s*\$(\w+)\[(["\']?)([^\]]+)\2\]\s*-->/i', function ($matches) use ($data) {
                $varName = $matches[1];
                $key = $matches[3]; // Key without quotes

                if (isset($data[$varName]) && is_array($data[$varName]) && isset($data[$varName][$key])) {
                    return htmlspecialchars($data[$varName][$key], ENT_QUOTES, 'UTF-8');
                }

                return ''; // Variable or key not found
            }, $content);

            // Pattern to match raw (unescaped) simple variables: <!--($variable)-->
            $content = preg_replace_callback('/<!--\s*\(\s*\$(\w+)\s*\)\s*-->/i', function ($matches) use ($data) {
                $varName = $matches[1];

                if (isset($data[$varName])) {
                    $value = $data[$varName];

                    // If it's a scalar value, return it raw (unescaped)
                    if (is_scalar($value)) {
                        return $value;
                    }

                    // If it's an array or object, return JSON representation
                    if (is_array($value) || is_object($value)) {
                        return json_encode($value);
                    }
                }

                return ''; // Variable not found
            }, $content);

            // Pattern to match simple variables: <!--$variable-->
            $content = preg_replace_callback('/<!--\s*\$(\w+)\s*-->/i', function ($matches) use ($data) {
                $varName = $matches[1];

                if (isset($data[$varName])) {
                    $value = $data[$varName];

                    // If it's a scalar value, return it
                    if (is_scalar($value)) {
                        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
                    }

                    // If it's an array or object, return JSON representation
                    if (is_array($value) || is_object($value)) {
                        return htmlspecialchars(json_encode($value), ENT_QUOTES, 'UTF-8');
                    }
                }

                return ''; // Variable not found
            }, $content);

            return $content;
        }

        /**
         * Process include directives in HTML content
         * Supports: <!--include:path/to/file.html-->
         * Supports: <!--include:path/to/file.html ['key'=>'value','key2'=>'value2']-->
         * Top-level includes without data context
         */
        function processIncludes($content, $baseDir, $data = [], $pluginName = null)
        {
            // First, protect includes that are inside foreach loops by temporarily replacing them
            $foreachPattern = '/<!--\s*foreach\s*\([^)]+\)\s*-->(.*?)<!--\s*endforeach\s*-->/is';
            $protectedBlocks = [];
            $blockIndex = 0;
            
            $content = preg_replace_callback($foreachPattern, function($matches) use (&$protectedBlocks, &$blockIndex) {
                $placeholder = "<!--PROTECTED_FOREACH_BLOCK_{$blockIndex}-->";
                $protectedBlocks[$blockIndex] = $matches[0];
                $blockIndex++;
                return $placeholder;
            }, $content);
            
            // Pattern to match include comments with optional parameters
            // Matches: <!--include:path--> or <!--include:path ['key'=>'value']-->
            $pattern = '/<!--\s*include:\s*([^\s\[]+)(?:\s*\[([^\]]+)\])?\s*-->/i';

            // Keep processing until no more includes are found (supports nested includes)
            $maxDepth = 10; // Prevent infinite loops
            $depth = 0;

            while (preg_match($pattern, $content) && $depth < $maxDepth) {
                $content = preg_replace_callback($pattern, function ($matches) use ($baseDir, $data, $pluginName) {
                    $includePath = trim($matches[1]);
                    $paramsString = isset($matches[2]) ? trim($matches[2]) : '';

                    // Parse parameters if provided
                    $includeParams = [];
                    if (!empty($paramsString)) {
                        $includeParams = parseIncludeParams($paramsString);
                    }

                    // Merge params with action data (action data overwrites include params - include params are defaults)
                    $mergedData = array_merge($includeParams, $data);

                    $projectRoot = dirname(dirname(__FILE__));

                    // Check for plugin syntax: //{plugin}//path (e.g., //contact//form.html)
                    if (preg_match('#^//([^/]+)//(.+)$#', $includePath, $pluginMatches)) {
                        $pluginNameFromPath = $pluginMatches[1];
                        $filePathInPlugin = $pluginMatches[2];

                        // The name indexes a directory, so reject anything that
                        // could steer loadEnvFile() at a .env outside the project
                        if (!isValidPluginName($pluginNameFromPath)) {
                            return "<!-- Include not found: {$includePath} -->";
                        }

                        // Load plugin .env file if it exists
                        $pluginEnvPath = $projectRoot . '/' . $pluginNameFromPath . '/.env';
                        loadEnvFile($pluginEnvPath);

                        // Build path to plugin views directory
                        $pluginViewsDir = $projectRoot . '/' . $pluginNameFromPath . '/views';
                        $fullPath = $pluginViewsDir . '/' . $filePathInPlugin;
                    }
                    // Build the full path
                    // If path starts with /, treat as absolute from views directory
                    else if (strpos($includePath, '/') === 0) {
                        // Regular absolute path from main views directory
                        $viewsDir = $projectRoot . '/views';
                        $fullPath = $viewsDir . $includePath;
                    } else {
                        // Relative path from current directory
                        $fullPath = $baseDir . '/' . $includePath;
                    }

                    // Swap in the translated fragment when one exists. This also
                    // normalises away a locale segment inherited from $baseDir,
                    // so relative includes work from inside a translated file.
                    $fullPath = resolveLocalized($fullPath);

                    // Containment check, not just existence: the path is built by
                    // concatenation and may still walk out of views/ or layouts/
                    $fullPath = resolveIncludePath($fullPath, $projectRoot);

                    if ($fullPath !== null) {
                        // Read the included file content
                        $includedContent = file_get_contents($fullPath);

                        // Process variables in the included content if data is provided
                        if (!empty($mergedData)) {
                            // Protect foreach blocks in included content so their inner
                            // if-statements aren't prematurely evaluated (iteration variables
                            // like $member[is_owner] don't exist as top-level data keys yet)
                            $protectedInnerForeach = [];
                            $innerBlockIndex = 0;
                            $foreachInnerPattern = '/<!--\s*foreach\s*\([^)]+\)\s*-->(.*?)<!--\s*endforeach\s*-->/is';
                            $includedContent = preg_replace_callback($foreachInnerPattern, function($m) use (&$protectedInnerForeach, &$innerBlockIndex) {
                                $ph = "<!--PROTECTED_INCLUDE_FOREACH_{$innerBlockIndex}-->";
                                $protectedInnerForeach[$innerBlockIndex] = $m[0];
                                $innerBlockIndex++;
                                return $ph;
                            }, $includedContent);

                            $includedContent = processIfStatements($includedContent, $mergedData);
                            $includedContent = processVariables($includedContent, $mergedData);

                            // Restore protected foreach blocks
                            foreach ($protectedInnerForeach as $idx => $block) {
                                $ph = "<!--PROTECTED_INCLUDE_FOREACH_{$idx}-->";
                                $includedContent = str_replace($ph, $block, $includedContent);
                            }
                        }

                        return $includedContent;
                    } else {
                        // Return a comment indicating the file was not found
                        return "<!-- Include not found: {$includePath} -->";
                    }
                }, $content);

                $depth++;
            }
            
            // Restore protected foreach blocks
            foreach ($protectedBlocks as $index => $block) {
                $placeholder = "<!--PROTECTED_FOREACH_BLOCK_{$index}-->";
                $content = str_replace($placeholder, $block, $content);
            }

            return $content;
        }

        /**
         * Process include directives within foreach loops
         * Supports: <!--include:path/to/file.html--> or <!--include('path/to/file.html')-->
         * Supports: <!--include:path/to/file.html ['key'=>'value']-->
         * Loop variables are available in the included file
         */
        function processIncludesInLoop($content, $loopData)
        {
            // Pattern to match include with optional parameters: <!--include:path ['key'=>'value']-->
            $pattern = '/<!--\s*include:\s*([^\s\[]+)(?:\s*\[([^\]]+)\])?\s*-->/i';

            $content = preg_replace_callback($pattern, function ($matches) use ($loopData) {
                $includePath = trim($matches[1]);
                $paramsString = isset($matches[2]) ? trim($matches[2]) : '';

                // Parse parameters if provided
                $includeParams = [];
                if (!empty($paramsString)) {
                    $includeParams = parseIncludeParams($paramsString);
                }

                // Merge params with loop data (loop data overwrites include params - include params are defaults)
                $mergedData = array_merge($includeParams, $loopData);

                // Get the content directory path
                $projectRoot = dirname(dirname(__FILE__));
                $contentDir = $projectRoot . '/views';

                // Check for plugin syntax: //{plugin}//path (e.g., //contact//form.html)
                if (preg_match('#^//([^/]+)//(.+)$#', $includePath, $pluginMatches)) {
                    $pluginNameFromPath = $pluginMatches[1];
                    $filePathInPlugin = $pluginMatches[2];

                    // The name indexes a directory, so reject anything that
                    // could steer loadEnvFile() at a .env outside the project
                    if (!isValidPluginName($pluginNameFromPath)) {
                        return "<!-- Include not found: {$includePath} -->";
                    }

                    // Load plugin .env file if it exists
                    $pluginEnvPath = $projectRoot . '/' . $pluginNameFromPath . '/.env';
                    loadEnvFile($pluginEnvPath);

                    // Build path to plugin views directory
                    $pluginViewsDir = $projectRoot . '/' . $pluginNameFromPath . '/views';
                    $fullPath = $pluginViewsDir . '/' . $filePathInPlugin;
                }
                // Build the full path
                // If path starts with /, it's already absolute from views directory
                else if (strpos($includePath, '/') === 0) {
                    // Absolute path from views directory
                    $fullPath = $contentDir . $includePath;
                } else {
                    // Relative path from views directory
                    $fullPath = $contentDir . '/' . $includePath;
                }

                $fullPath = resolveLocalized($fullPath);

                // Containment check, not just existence: the path is built by
                // concatenation and may still walk out of views/ or layouts/
                $fullPath = resolveIncludePath($fullPath, $projectRoot);

                if ($fullPath !== null) {
                    // Read the included file content
                    $includedContent = file_get_contents($fullPath);

                    // Don't process variables here - just return the content
                    // Variables will be processed in the main loop in processForeachLoops
                    return $includedContent;
                } else {
                    // Return a comment indicating the file was not found
                    return "<!-- Include not found: {$includePath} -->";
                }
            }, $content);

            return $content;
        }

        /**
         * Serve 404 error page
         */
        function serve404($contentDir)
        {
            $notFoundPath = resolveLocalized($contentDir . '/404.html');

            if (file_exists($notFoundPath) && is_file($notFoundPath)) {
                outputHtml(file_get_contents($notFoundPath));
            } else {
                // Fallback 404 message if 404.html doesn't exist
                echo '<!DOCTYPE html>
                <html lang="en">
                <head><meta charset="UTF-8">
                    <meta name="viewport" content="width=device-width, initial-scale=1.0">
                    <title>404 - Page Not Found</title>
                    <style>
                        body {
                            font-family: Arial, sans-serif;
                            display: flex;
                            justify-content: center;
                            align-items: center;
                            height: 100vh;
                            margin: 0;
                            background-color: #f5f5f5;
                        }
                        .error-container {
                            text-align: center;
                            padding: 2rem;
                        }
                        h1 {
                            font-size: 4rem;
                            margin: 0;
                            color: #333;
                        }
                        p {
                            font-size: 1.2rem;
                            color: #666;
                        }
                    </style>
                </head>
                <body>
                    <div class="error-container">
                        <h1>404</h1>
                        <p>Page not found</p>
                    </div>
                </body>
                </html>';
            }
            exit;
        }

        // The session is lazy. A visitor who already has a session cookie gets
        // the session back before any action runs. A new visitor gets no session
        // and no cookie until a page or an action needs one: <!--csrf-->,
        // setFlash(), a locale prefix, or a write to $_SESSION. Without the
        // cookie, a proxy or a CDN can cache the page.
        resumeSession();

        // A write to $_SESSION without a session (for example in an action that
        // ends with exit) starts the session here, if the headers are not sent
        register_shutdown_function('persistSessionWrites');

        // Get the requested path
        $requestUri = $_SERVER['REQUEST_URI'];
        $path = parse_url($requestUri, PHP_URL_PATH);

        // Check if .htaccess provided a route override
        if (isset($_GET['__route'])) {
            $path = $_GET['__route'];
            unset($_GET['__route']);
        } else {
            // Remove leading slash
            $path = ltrim($path, '/');
        }

        // Security: Validate path to prevent path traversal attacks
        // - Must start with letter or number
        // - Can contain letters, numbers, forward slash, dash, underscore
        // - Can optionally end with .extension (e.g., .json, .html)
        // - Block any path containing .. (parent directory traversal)
        if (!empty($path)) {
            if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9\/_-]*(?:\.[a-zA-Z0-9]+)?$/', $path) || strpos($path, '..') !== false) {
                http_response_code(400);
                echo "Bad Request";
                exit;
            }
        }

        // Locale: the URL prefix is the single source of truth for the language
        // being served. The default locale is never prefixed, so existing URLs
        // do not move when a site starts offering translations.
        $locales = availableLocales();

        if (!empty($locales)) {
            $segments = explode('/', $path);
            $firstSegment = $segments[0];

            if (in_array($firstSegment, $locales, true)) {
                $remaining = implode('/', array_slice($segments, 1));

                if ($firstSegment === defaultLocale()) {
                    // Keep one canonical URL per page, /en/about is a duplicate
                    redirect('/' . $remaining, 301);
                }

                $_ENV['LOCALE'] = $firstSegment;

                // Keep the language for LOCALE_REDIRECT on the next visit.
                // This needs a session, so a prefixed URL sets the cookie.
                startSession();
                $_SESSION['locale'] = $firstSegment;
                $path = $remaining;
            } else {
                $_ENV['LOCALE'] = defaultLocale();

                // Only the bare root is content negotiated. Negotiating a real
                // URL would serve different content from the same address,
                // which breaks caching and confuses crawlers.
                if ($path === ''
                    && !empty($_ENV['LOCALE_REDIRECT'])
                    && filter_var($_ENV['LOCALE_REDIRECT'], FILTER_VALIDATE_BOOLEAN)) {
                    $preferred = detectPreferredLocale();

                    if ($preferred !== '' && $preferred !== defaultLocale()) {
                        redirect('/' . $preferred . '/', 302);
                    }
                }
            }
        }

        // If path is empty, use index
        if (empty($path)) {
            $path = 'index';
        }

        // If path ends with a slash, append 'index'
        if (substr($path, -1) === '/') {
            $path = rtrim($path, '/') . '/index';
        }

        // Define the content directory (relative to this file)
        $contentDir = $projectRoot . '/views';
        $actionsDir = $projectRoot . '/actions';

        // Check if request is for JSON response
        $isJsonRequest = false;
        $basePath = $path;

        if (preg_match('/\.json$/', $path)) {
            $isJsonRequest = true;
            $basePath = preg_replace('/\.json$/', '', $path);
        }

        // Remember the locale independent route so <!--hreflang--> can rebuild
        // this same page's address in every other language
        $_ENV['ROUTE'] = $basePath;

        // Build the file path. Views are localised, actions are not - actions
        // are code, and code does not get translated.
        $filePath = resolveLocalized($contentDir . '/' . $basePath . '.html');
        $actionFile = $actionsDir . '/' . $basePath . '.php';

        // Extract potential plugin name (first URL segment) for fallback
        $pathSegments = explode('/', $basePath);
        $potentialPlugin = $pathSegments[0];
        $pluginDir = $projectRoot . '/' . $potentialPlugin;
        $pluginRoute = count($pathSegments) > 1 ? implode('/', array_slice($pathSegments, 1)) : 'index';
        
        // Determine action source: project first, then plugin
        $finalActionFile = null;
        $finalActionsDir = null;
        $finalActionRoute = null;
        
        if (file_exists($actionFile) && is_file($actionFile)) {
            // Use project action
            $finalActionFile = $actionFile;
            $finalActionsDir = $actionsDir;
            $finalActionRoute = $basePath;
        } else if (is_dir($pluginDir)) {
            // Check plugin action as fallback
            $pluginActionsDir = $pluginDir . '/actions';
            $pluginActionFile = $pluginActionsDir . '/' . $pluginRoute . '.php';
            
            if (file_exists($pluginActionFile) && is_file($pluginActionFile)) {
                $finalActionFile = $pluginActionFile;
                $finalActionsDir = $pluginActionsDir;
                $finalActionRoute = $pluginRoute;
            }
        }
        
        // Determine view source: project first, then plugin
        $finalViewFile = null;
        $finalPluginName = null;
        
        if (file_exists($filePath) && is_file($filePath)) {
            // Use project view
            $finalViewFile = $filePath;
            $finalPluginName = null;
        } else if (is_dir($pluginDir)) {
            // Check plugin view as fallback
            $pluginViewsDir = $pluginDir . '/views';
            $pluginFilePath = resolveLocalized($pluginViewsDir . '/' . $pluginRoute . '.html');

            if (file_exists($pluginFilePath) && is_file($pluginFilePath)) {
                $finalViewFile = $pluginFilePath;
                $finalPluginName = $potentialPlugin;
            }
        }
        
        // Set PLUGIN environment variable if plugin is being used
        if ($finalPluginName !== null) {
            $_ENV['PLUGIN'] = $finalPluginName;
            // Load plugin .env file if it exists
            $pluginEnvPath = $pluginDir . '/.env';
            loadEnvFile($pluginEnvPath);
        } else if ($finalActionsDir !== null && strpos($finalActionsDir, '/' . $potentialPlugin . '/actions') !== false) {
            $_ENV['PLUGIN'] = $potentialPlugin;
            // Load plugin .env file if it exists
            $pluginEnvPath = $pluginDir . '/.env';
            loadEnvFile($pluginEnvPath);
        }
        
        // Now serve based on what we found. A .json route asks for the data
        // rather than the page, so it skips the view even when one exists.
        if ($finalViewFile && !$isJsonRequest) {
            // We have a view file - execute action if available and serve view
            $actionData = [];
            if ($finalActionFile) {
                $actionData = executeAction($finalActionRoute, $finalActionsDir);

                // Start the session now if the action wrote to $_SESSION. The
                // cookie header must go out before the page is sent.
                persistSessionWrites();
            }
            outputHtml(serveFile($finalViewFile, $actionData, $finalPluginName));
            exit;
        } else if ($finalActionFile) {
            // No view, or .json was requested - execute action only (API endpoint)
            $actionData = executeAction($finalActionRoute, $finalActionsDir);

            // Start the session now if the action wrote to $_SESSION
            persistSessionWrites();

            // json_encode leaves < and > alone, so emitting this under the
            // default text/html makes any reflected value executable markup.
            // An action that set its own Content-Type keeps it.
            $contentTypeReplaced = false;

            foreach (headers_list() as $sentHeader) {
                if (stripos($sentHeader, 'Content-Type:') === 0 && stripos($sentHeader, 'text/html') === false) {
                    $contentTypeReplaced = true;
                    break;
                }
            }

            if (!$contentTypeReplaced) {
                header('Content-Type: application/json; charset=UTF-8');
            }

            // Return JSON response
            http_response_code(200);
            echo json_encode($actionData);
            exit;
        }

        // Not found in main directories or plugin - serve 404
        http_response_code(404);
        echo serve404($contentDir);
        exit;
    }
}

/**
 * Process translation directives in HTML content
 * Supports: <!--t:Read more--> (looks the text up in lang/{locale}.php)
 * Supports: <!--t:Showing {count} results ['count'=>42]--> (with placeholders)
 *
 * The source text is the key, so a missing translation renders the text as
 * written. Translations are emitted as authored because dictionaries are
 * project files and may legitimately contain markup, but values substituted
 * into placeholders are escaped.
 */
if (!function_exists('processTranslations')) {
    function processTranslations($content)
    {
        // The text may not run past a closing --> and may not span lines, so
        // that one directive can never swallow the markup up to the next one.
        $text = '((?:(?!-->).)*?)';

        // Parameterised form first. The => inside the brackets is what tells a
        // parameter list apart from square brackets that are part of the text
        $content = preg_replace_callback('/<!--\s*t:\s*' . $text . '\s*\[([^\[\]]*=>[^\[\]]*)\]\s*-->/', function ($matches) {
            return __(trim($matches[1]), parseIncludeParams($matches[2]));
        }, $content);

        // Plain form
        $content = preg_replace_callback('/<!--\s*t:\s*' . $text . '\s*-->/', function ($matches) {
            return __(trim($matches[1]));
        }, $content);

        return $content;
    }
}

/**
 * Process locale directives in HTML content
 * Supports: <!--locale--> (current locale code, for <html lang="...">)
 * Supports: <!--hreflang--> (alternate link tags for every configured locale)
 */
if (!function_exists('processLocaleShortcodes')) {
    function processLocaleShortcodes($content)
    {
        $content = preg_replace_callback('/<!--\s*locale\s*-->/i', function () {
            return htmlspecialchars(currentLocale(), ENT_QUOTES, 'UTF-8');
        }, $content);

        $content = preg_replace_callback('/<!--\s*hreflang\s*-->/i', function () {
            $locales = availableLocales();

            if (count($locales) < 2) {
                return '';
            }

            // BASE_URL keeps the alternates absolute, which is what crawlers
            // expect. Without it fall back to the requested host.
            if (!empty($_ENV['BASE_URL'])) {
                $baseUrl = rtrim($_ENV['BASE_URL'], '/');
            } else {
                $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
                $baseUrl = $host === '' ? '' : $scheme . '://' . $host;
            }

            $route = isset($_ENV['ROUTE']) ? $_ENV['ROUTE'] : '';
            $tags = [];

            foreach ($locales as $locale) {
                $url = htmlspecialchars($baseUrl . localeUrl($route, $locale), ENT_QUOTES, 'UTF-8');
                $tags[] = '<link rel="alternate" hreflang="' . htmlspecialchars($locale, ENT_QUOTES, 'UTF-8') . '" href="' . $url . '">';
            }

            $defaultUrl = htmlspecialchars($baseUrl . localeUrl($route, defaultLocale()), ENT_QUOTES, 'UTF-8');
            $tags[] = '<link rel="alternate" hreflang="x-default" href="' . $defaultUrl . '">';

            return implode("\n", $tags);
        }, $content);

        return $content;
    }
}

/**
 * Helper functions. This function should be used in the actions
 */

/**
 * Start the session, with safe cookie settings
 *
 * The engine calls this only when a request needs a session, so pages without
 * forms, flash messages or session data send no cookie. Call it from an action
 * before session functions such as session_regenerate_id(). It is safe to call
 * more than once. Values written to $_SESSION before the start are kept.
 *
 * @return bool True when the session is active
 */
if (!function_exists('startSession')) {
    function startSession()
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return true;
        }

        if (session_status() === PHP_SESSION_DISABLED) {
            return false;
        }

        // The cookie is a header, so it cannot go out after the body has started
        if (headers_sent($file, $line)) {
            trigger_error("The session cannot start: output started at {$file}:{$line}", E_USER_WARNING);
            return false;
        }

        // Keep values that were written before the session started.
        // session_start() replaces $_SESSION with the stored data.
        $pending = (isset($_SESSION) && is_array($_SESSION)) ? $_SESSION : [];

        // strict_mode makes PHP refuse a session id it did not issue, which
        // is what stops an attacker fixing a victim's session in advance.
        // The cookie is script-inaccessible, and https-only when the request
        // arrived over https, directly or through a proxy.
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.cookie_samesite', 'Lax');

        if ($isHttps) {
            ini_set('session.cookie_secure', '1');
        }

        if (!session_start()) {
            return false;
        }

        if (!empty($pending)) {
            $_SESSION = array_replace($_SESSION, $pending);
        }

        return true;
    }
}

/**
 * Resume the session only when the visitor already has a session cookie
 *
 * A visitor without the cookie gets an empty $_SESSION array, so code that
 * reads it gets no warning, and no session starts.
 *
 * @return bool True when the session is active
 */
if (!function_exists('resumeSession')) {
    function resumeSession()
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return true;
        }

        $name = session_name();

        if (isset($_COOKIE[$name]) && is_string($_COOKIE[$name]) && $_COOKIE[$name] !== '') {
            return startSession();
        }

        if (!isset($_SESSION) || !is_array($_SESSION)) {
            $_SESSION = [];
        }

        return false;
    }
}

/**
 * Start the session if code wrote to $_SESSION while no session was active
 *
 * Actions written for the old engine, which always started the session, set
 * $_SESSION values directly. This keeps those values.
 */
if (!function_exists('persistSessionWrites')) {
    function persistSessionWrites()
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        // Nothing to keep. At shutdown, also do nothing when the headers are
        // already sent, because startSession() can then only warn.
        if (empty($_SESSION) || !is_array($_SESSION) || headers_sent()) {
            return;
        }

        startSession();
    }
}

/**
 * Generate or retrieve CSRF token from session
 *
 * The token needs a session, so this starts one.
 */
if (!function_exists('getCsrfToken')) {
    function getCsrfToken()
    {
        startSession();

        if (!isset($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }
}

/**
 * Tell if the site runs in production
 *
 * ENVIRONMENT=PRODUCTION (any letter case) turns production on. The value comes
 * from .env, or else from the server environment.
 *
 * @return bool
 */
if (!function_exists('isProduction')) {
    function isProduction()
    {
        $value = isset($_ENV['ENVIRONMENT']) ? $_ENV['ENVIRONMENT'] : getenv('ENVIRONMENT');

        return is_string($value) && strcasecmp(trim($value), 'production') === 0;
    }
}

/**
 * Find the end of a tag, after its closing ">"
 *
 * A ">" inside a quoted attribute value does not end the tag.
 *
 * @param string $html
 * @param int $from The position after the tag name
 * @return int The position after the ">", or the length of $html if the tag
 *             does not close
 */
if (!function_exists('findTagEnd')) {
    function findTagEnd($html, $from)
    {
        $length = strlen($html);
        $i = $from;

        while ($i < $length) {
            $i += strcspn($html, "\"'>", $i);

            if ($i >= $length) {
                return $length;
            }

            if ($html[$i] === '>') {
                return $i + 1;
            }

            // Skip the quoted value. An unclosed quote runs to the end.
            $quoteEnd = strpos($html, $html[$i], $i + 1);

            if ($quoteEnd === false) {
                return $length;
            }

            $i = $quoteEnd + 1;
        }

        return $length;
    }
}

/**
 * Remove the HTML comments from a rendered page
 *
 * The page is read once from start to end, with no regular expression over the
 * whole page, so a large page cannot hit the PCRE backtrack limit. Tags are
 * copied as they are, so a "<!--" in an attribute value stays. The text inside
 * <script>, <style>, <textarea> and <title> is not HTML, so a "<!--" there is
 * not a comment, and it stays. A comment that is alone on its line is removed
 * with its line, so the page gets no empty lines. An unclosed comment stays.
 *
 * @param string $html
 * @return string
 */
if (!function_exists('stripHtmlComments')) {
    function stripHtmlComments($html)
    {
        $rawTextElements = ['script', 'style', 'textarea', 'title'];
        $length = strlen($html);
        $out = '';
        $pos = 0;

        while ($pos < $length) {
            $lt = strpos($html, '<', $pos);

            if ($lt === false) {
                $out .= substr($html, $pos);
                break;
            }

            // A comment. "<!-->" and "<!--->" are complete (empty) comments.
            if (substr($html, $lt, 4) === '<!--') {
                if (substr($html, $lt + 4, 1) === '>') {
                    $end = $lt + 5;
                } else if (substr($html, $lt + 4, 2) === '->') {
                    $end = $lt + 6;
                } else {
                    $close = strpos($html, '-->', $lt + 4);

                    if ($close === false) {
                        $out .= substr($html, $pos);
                        break;
                    }

                    $end = $close + 3;
                }

                // The indent before the comment: spaces and tabs back to the
                // line start. Text before $pos is already copied or removed.
                $indentStart = $lt;

                while ($indentStart > $pos && ($html[$indentStart - 1] === ' ' || $html[$indentStart - 1] === "\t")) {
                    $indentStart--;
                }

                $atLineStart = $indentStart === 0 || $html[$indentStart - 1] === "\n";

                // The spaces and tabs after the comment, up to the line end
                $after = $end;

                while ($after < $length && ($html[$after] === ' ' || $html[$after] === "\t")) {
                    $after++;
                }

                if ($after === $length) {
                    $lineEnd = $length;
                } else if ($html[$after] === "\n") {
                    $lineEnd = $after + 1;
                } else if ($html[$after] === "\r" && substr($html, $after + 1, 1) === "\n") {
                    $lineEnd = $after + 2;
                } else {
                    $lineEnd = null;
                }

                if ($atLineStart && $lineEnd !== null) {
                    // The comment fills its whole line: remove the line
                    $out .= substr($html, $pos, $indentStart - $pos);
                    $pos = $lineEnd;
                } else {
                    // The comment shares its line: keep the spaces around it
                    $out .= substr($html, $pos, $lt - $pos);
                    $pos = $end;
                }

                continue;
            }

            $out .= substr($html, $pos, $lt - $pos);

            // A start or end tag: copy it as it is, attributes included
            if (preg_match('/\G<(\/?)([a-zA-Z][a-zA-Z0-9:-]*)/', $html, $matches, 0, $lt)) {
                $tagEnd = findTagEnd($html, $lt + strlen($matches[0]));
                $name = strtolower($matches[2]);

                // A raw text element: copy its content up to its end tag
                if ($matches[1] === '' && in_array($name, $rawTextElements, true)) {
                    $search = $tagEnd;
                    $closeTag = false;

                    while (($found = stripos($html, '</' . $name, $search)) !== false) {
                        $next = substr($html, $found + 2 + strlen($name), 1);

                        // "</scripts" is not the end tag, "</script>" and "</script " are
                        if ($next === '' || strpos(" \t\r\n\f/>", $next) !== false) {
                            $closeTag = $found;
                            break;
                        }

                        $search = $found + 1;
                    }

                    if ($closeTag === false) {
                        $out .= substr($html, $lt);
                        break;
                    }

                    $tagEnd = findTagEnd($html, $closeTag + 2 + strlen($name));
                }

                $out .= substr($html, $lt, $tagEnd - $lt);
                $pos = $tagEnd;
                continue;
            }

            // A doctype ("<!" + text) or a processing instruction ("<" + "?"):
            // copy up to the ">". (A literal question mark and ">" here would end PHP.)
            if ($lt + 1 < $length && ($html[$lt + 1] === '!' || $html[$lt + 1] === '?')) {
                $tagEnd = findTagEnd($html, $lt + 2);
                $out .= substr($html, $lt, $tagEnd - $lt);
                $pos = $tagEnd;
                continue;
            }

            // Any other "<" is text
            $out .= '<';
            $pos = $lt + 1;
        }

        return $out;
    }
}

/**
 * Send a rendered HTML page to the browser
 *
 * In production, the HTML comments are removed first: notes for developers,
 * "Include not found" messages and directives that did not expand.
 *
 * @param string $html
 */
if (!function_exists('outputHtml')) {
    function outputHtml($html)
    {
        echo isProduction() ? stripHtmlComments($html) : $html;
    }
}

/**
 * Process CSRF token directives in HTML content
 * Supports: <!--csrf--> (full hidden input field)
 * Supports: <!--csrf_token--> (just the token value)
 */
if (!function_exists('processCsrfTokens')) {
    function processCsrfTokens($content)
    {
        // Only a page with a form needs the token, and so a session. Other
        // pages must not start one, or every page would set a cookie.
        if (!preg_match('/<!--\s*csrf(?:_token)?\s*-->/i', $content)) {
            return $content;
        }

        $token = getCsrfToken();
        $csrfField = '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($token, ENT_QUOTES, 'UTF-8') . '">';

        // Replace <!--csrf_token--> with just the token value (must be first to avoid matching <!--csrf-->)
        $content = preg_replace('/<!--\s*csrf_token\s*-->/i', htmlspecialchars($token, ENT_QUOTES, 'UTF-8'), $content);

        // Replace <!--csrf--> with the full CSRF input field
        $content = preg_replace('/<!--\s*csrf\s*-->/i', $csrfField, $content);

        return $content;
    }
}

/**
 * Process date shortcode directives in HTML content
 * Supports: <!--date--> (default format: Y-m-d H:i:s)
 * Supports: <!--date Y--> (custom format: just year)
 * Supports: <!--date d/m/Y--> (custom format: day/month/year)
 * Uses PHP date() format parameters
 */
if (!function_exists('processDateShortcodes')) {
    function processDateShortcodes($content)
    {
        // Pattern to match <!--date format--> with optional format parameter
        $content = preg_replace_callback('/<!--\s*date(?:\s+([^-]+?))?\s*-->/i', function($matches) {
            // Default format if none specified
            $format = isset($matches[1]) && !empty(trim($matches[1])) ? trim($matches[1]) : 'Y-m-d H:i:s';
            
            // Return formatted date
            return date($format);
        }, $content);

        return $content;
    }
}

/**
 * Process pagination shortcode directive in HTML content
 * Supports: <!--pagination--> (displays pagination navigation, uses PAGINATION env var or defaults to 10)
 * Supports: <!--pagination 20--> (displays pagination with custom items per page)
 * Requires $totalRecords from action data
 * Uses query parameter 'page' to determine current page (defaults to 1)
 */
if (!function_exists('processPaginationShortcode')) {
    function processPaginationShortcode($content, $data = [])
    {
        // Pattern to match <!--pagination--> or <!--pagination 20-->
        $content = preg_replace_callback('/<!--\s*pagination(?:\s+(\d+))?\s*-->/i', function($matches) use ($data) {
            // Get items per page from shortcode parameter, or PAGINATION env var, or default to 10
            if (isset($matches[1]) && !empty($matches[1])) {
                $itemsPerPage = (int)$matches[1];
            } elseif (isset($_ENV['PAGINATION']) && !empty($_ENV['PAGINATION'])) {
                $itemsPerPage = (int)$_ENV['PAGINATION'];
            } else {
                $itemsPerPage = 10;
            }
            
            // Get total records from action data
            $totalRecords = isset($data['totalRecords']) ? (int)$data['totalRecords'] : 0;
            
            // Calculate total pages
            $totalPages = $totalRecords > 0 ? (int)ceil($totalRecords / $itemsPerPage) : 0;
            
            // If no pages, return empty string
            if ($totalPages <= 0) {
                return '';
            }
            
            // Get current page from query parameter (default to 1)
            $currentPage = isset($_GET['page']) ? (int)$_GET['page'] : 1;
            
            // Ensure current page is within valid range
            if ($currentPage < 1) {
                $currentPage = 1;
            } elseif ($currentPage > $totalPages) {
                $currentPage = $totalPages;
            }
            
            // Build pagination HTML with class indicating single page
            $paginationClass = 'pagination';
            if ($totalPages <= 1) {
                $paginationClass .= ' single-page';
            }
            $html = '<div class="' . $paginationClass . '">';
            
            // Get current URL without page parameter. REQUEST_URI is whatever the
            // client sent and is never validated by the router - under a rewrite
            // it is not even the route - so every URL built from it is escaped.
            $baseUrl = strtok($_SERVER['REQUEST_URI'], '?');
            $queryParams = $_GET;
            unset($queryParams['page']);
            $queryString = http_build_query($queryParams);
            $separator = $queryString ? '&' : '';

            $pageUrl = function ($page) use ($baseUrl, $queryString, $separator) {
                return htmlspecialchars(
                    $baseUrl . '?' . $queryString . $separator . 'page=' . $page,
                    ENT_QUOTES,
                    'UTF-8'
                );
            };

            // First page button
            if ($currentPage > 1) {
                $html .= '<a href="' . $pageUrl(1) . '" class="first">«</a>';
            } else {
                $html .= '<span class="disabled first">«</span>';
            }

            // Previous page button
            if ($currentPage > 1) {
                $prevPage = $currentPage - 1;
                $html .= '<a href="' . $pageUrl($prevPage) . '" class="prev">‹</a>';
            } else {
                $html .= '<span class="disabled prev">‹</span>';
            }
            
            // Page numbers with current page in center
            $startPage = max(1, $currentPage - 2);
            $endPage = min($totalPages, $currentPage + 2);
            
            // Adjust if we're near the beginning or end
            if ($currentPage <= 2) {
                $endPage = min($totalPages, 5);
            } elseif ($currentPage >= $totalPages - 1) {
                $startPage = max(1, $totalPages - 4);
            }
            
            for ($i = $startPage; $i <= $endPage; $i++) {
                $position = $i - $currentPage;
                $positionClass = '';
                
                if ($position < 0) {
                    $positionClass = 'prev-' . abs($position);
                } elseif ($position > 0) {
                    $positionClass = 'next-' . $position;
                } else {
                    $positionClass = 'page-0';
                }
                
                if ($i == $currentPage) {
                    $html .= '<span class="current ' . $positionClass . '">' . $i . '</span>';
                } else {
                    $html .= '<a href="' . $pageUrl($i) . '" class="' . $positionClass . '">' . $i . '</a>';
                }
            }

            // Next page button
            if ($currentPage < $totalPages) {
                $nextPage = $currentPage + 1;
                $html .= '<a href="' . $pageUrl($nextPage) . '" class="next">›</a>';
            } else {
                $html .= '<span class="disabled next">›</span>';
            }

            // Last page button
            if ($currentPage < $totalPages) {
                $html .= '<a href="' . $pageUrl($totalPages) . '" class="last">»</a>';
            } else {
                $html .= '<span class="disabled last">»</span>';
            }
            
            $html .= '</div>';
            
            return $html;
        }, $content);

        return $content;
    }
}

/**
 * Process flash message directives in HTML content
 * Supports: <!--flush--> (displays all flash messages wrapped in divs with class based on key)
 * Supports: <!--flush:key--> (displays specific flash message by key wrapped in div)
 */
if (!function_exists('processFlashMessages')) {
    function processFlashMessages($content)
    {
        // A page without a flush directive has nothing to show. A visitor
        // without a session cookie has no messages, so no session starts and
        // the directives render as nothing, as an empty session did before.
        if (!preg_match('/<!--\s*flush(?::\s*\w+)?\s*-->/i', $content)) {
            return $content;
        }

        if (!resumeSession()) {
            return preg_replace('/<!--\s*flush(?::\s*\w+)?\s*-->/i', '', $content);
        }

        // Pattern to match <!--flush:key--> for specific flash messages
        $content = preg_replace_callback('/<!--\s*flush:\s*(\w+)\s*-->/i', function ($matches) {
            $key = $matches[1];
            $message = getFlash($key);

            if ($message !== null) {
                $escapedMessage = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
                $escapedKey = htmlspecialchars($key, ENT_QUOTES, 'UTF-8');
                return '<div class="flash-' . $escapedKey . '">' . $escapedMessage . '</div>';
            }

            return '';
        }, $content);

        // Pattern to match <!--flush--> for all flash messages
        $content = preg_replace_callback('/<!--\s*flush\s*-->/i', function ($matches) {
            if (!isset($_SESSION['flash']) || empty($_SESSION['flash'])) {
                return '';
            }

            $output = '';
            foreach ($_SESSION['flash'] as $key => $message) {
                $escapedMessage = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
                $escapedKey = htmlspecialchars($key, ENT_QUOTES, 'UTF-8');
                $output .= '<div class="flash-' . $escapedKey . '">' . $escapedMessage . '</div>';
            }

            // Clear all flash messages after displaying
            $_SESSION['flash'] = [];

            return $output;
        }, $content);

        return $content;
    }
}

/**
 * Helper function to verify CSRF token
 * Verify CSRF token from POST request
 * Call this function in your form processing code
 */
if (!function_exists('verifyCsrf')) {
    function verifyCsrf($token = null)
    {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            // The token is in the session. Without a session cookie, there is
            // no token, and the check below fails as it must.
            resumeSession();

            if ($token === null) {
                $token = $_POST['csrf_token'] ?? '';
            }
            $sessionToken = $_SESSION['csrf_token'] ?? '';

            // Both sides default to '' and hash_equals('', '') is true, so an
            // absent token would otherwise validate against an unseeded session
            if ($sessionToken === '' || !is_string($token) || $token === '' || !hash_equals($sessionToken, $token)) {
                http_response_code(403);
                die('CSRF token validation failed');
            }
        }
    }
}

/**
 * Helper function to redirect
 * Redirect to another page
 */
if (!function_exists('redirect')) {
    function redirect($url, $statusCode = 302)
    {
        // Keep $_SESSION writes made before the redirect, e.g. a login
        persistSessionWrites();

        header("Location: $url", true, $statusCode);
        exit;
    }
}
/**
 * Helper function to print json data
 * @param mixed $data
 * @param mixed $statusCode
 * @return never
 */
if (!function_exists('json')) {
    function json($data = [], $statusCode = 200)
    {
        // The session cookie must go out before the body
        persistSessionWrites();

        http_response_code($statusCode);
        header('Content-Type: application/json');
        echo json_encode($data);
        exit;
    }
}

/**
 * Set flash message in session
 */
if (!function_exists('setFlash')) {
    function setFlash($key, $value)
    {
        // The message is shown on the next request, so it needs a session
        startSession();

        if (!isset($_SESSION['flash'])) {
            $_SESSION['flash'] = [];
        }
        $_SESSION['flash'][$key] = $value;
    }
}

/**
 * Get and clear flash message from session
 */
if (!function_exists('getFlash')) {
    function getFlash($key, $default = null)
    {
        // Without a session cookie there are no messages to read
        resumeSession();

        if (!isset($_SESSION['flash'][$key])) {
            return $default;
        }
        $value = $_SESSION['flash'][$key];
        unset($_SESSION['flash'][$key]);
        return $value;
    }
}

/**
 * Get POST data safely
 *
 * The value comes back HTML escaped, which makes it safe to print but not safe
 * to put in a query - use a prepared statement for that, and escape at the
 * point of output rather than relying on this.
 */
if (!function_exists('getPost')) {
    function getPost($key, $default = null, $variables = [])
    {
        if (!$variables) {
            $variables = $_POST;
        }
        $value = $variables[$key] ?? null;

        // Only a missing value falls back: "0" and "" are answers, not absences
        if ($value === null) {
            return $default;
        }

        return is_scalar($value) ? htmlspecialchars($value, ENT_QUOTES, 'UTF-8') : $default;
    }
}

/**
 * Get GET data safely
 *
 * The value comes back HTML escaped, which makes it safe to print but not safe
 * to put in a query - use a prepared statement for that, and escape at the
 * point of output rather than relying on this.
 */
if (!function_exists('getQuery')) {
    function getQuery($key, $default = null, $variables = [])
    {
        if (!$variables) {
            $variables = $_GET;
        }
        $value = $variables[$key] ?? null;

        // Only a missing value falls back: "0" and "" are answers, not absences
        if ($value === null) {
            return $default;
        }

        return is_scalar($value) ? htmlspecialchars($value, ENT_QUOTES, 'UTF-8') : $default;
    }
}
