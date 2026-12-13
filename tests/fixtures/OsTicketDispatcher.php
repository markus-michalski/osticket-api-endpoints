<?php
/**
 * osTicket's URL dispatcher, copied from osTicket v1.18.5
 * (include/class.dispatcher.php, GPL v2) for the routing tests.
 *
 * The matching and dispatch logic is kept as in core on purpose: a route
 * that works against a simplified stub can still fail in osTicket. Two core
 * details the plugin's routes depend on:
 * - UrlMatcher::matches() compares the request method with `!=` against a
 *   single method string, so one route serves one method.
 * - dispatch() drops the named groups and passes the numbered matches as
 *   positional arguments; an unmatched optional trailing group is missing.
 *
 * Trimmed copy: the matching and dispatch rules (including sub-dispatchers
 * for routes such as /tasks/) are core's. Left out are lazy loading from
 * files, include_urls(), extend() and reverse(), which the plugin does not
 * use. The dynamic properties are declared (PHP 8.2+ reports them as
 * deprecated), and the "no route" answer goes through the Http mock.
 */

if (!class_exists('Dispatcher')) {
    class Dispatcher {
        public array $urls = [];
        public $file;

        function __construct($file = false) {
            $this->urls = array();
            $this->file = $file;
        }

        function resolve($url, $args = null) {
            # Support HTTP method emulation with the _method GET argument
            if ($_SERVER['REQUEST_METHOD'] == 'POST'
                    && isset($_POST['_method'])
                    && in_array(strtoupper($_POST['_method']), array('PUT', 'PATCH', 'DELETE'))) {
                $_SERVER['REQUEST_METHOD'] = strtoupper($_POST['_method']);
                unset($_POST['_method']);
            }
            // Decode URL for accurate matching
            $url = urldecode($url);
            foreach ($this->urls as $matcher) {
                if ($matcher->matches($url)) {
                    return $matcher->dispatch($url, $args);
                }
            }
            Http::response(400, __("URL not supported"));
        }

        function append($url, $prefix = false) {
            if ($prefix) { $url->setPrefix($prefix); }
            array_push($this->urls, $url);
        }
    }
}

if (!class_exists('UrlMatcher')) {
    class UrlMatcher {
        public $regex;
        public $func;
        public $args;
        public $prefix;
        public $method;
        public $matches;

        function __construct($regex, $func, $args = false, $method = false) {
            # Add the slashes for the Perl syntax
            $this->regex = "@" . $regex . "@";
            $this->func = $func;
            $this->args = ($args) ? $args : array();
            $this->prefix = false;
            $this->method = $method;
        }

        function setPrefix($prefix) { $this->prefix = $prefix; }

        function matches($url) {
            if ($this->method && $_SERVER['REQUEST_METHOD'] != $this->method) {
                return false;
            }
            return preg_match($this->regex, $url, $this->matches) == 1;
        }

        function dispatch($url, $prev_args = null) {
            # Remove named values from the match array
            $f = array_filter(array_keys($this->matches), 'is_numeric');
            $this->matches = array_intersect_key($this->matches, array_flip($f));

            if (is_object($this->func) && (@get_class($this->func) == "Dispatcher")) {
                # Trim the leading match off the $url and call the
                # sub-dispatcher, passing the arguments matched so far.
                return $this->func->resolve(
                    substr($url, strlen($this->matches[0])),
                    array_merge(($prev_args) ? $prev_args : array(),
                        array_slice($this->matches, 1)));
            }

            # Drop the first item of the matches array (which is the whole
            # matched url). Then merge in any initial arguments.
            unset($this->matches[0]);

            if (is_array($prev_args))
                $args = array_merge($prev_args, $this->matches);
            else $args = $this->matches;
            # Add in static args specified in the constructor
            $args = array_merge($args, $this->args);
            # Apply the $prefix given
            list($class, $func) = $this->apply_prefix();
            if ($class) {
                $class = new $class;
                if (!$class->access())
                    Http::response(403, __('Access Denied!!!'));
                $func = array($class, $func);
            }

            if (!is_callable($func))
                Http::response(500, __('Dispatcher compile error. Function not callable'));

            return call_user_func_array($func, $args);
        }

        function apply_prefix() {
            if (is_array($this->func)) { list($class, $func) = $this->func; }
            else { $func = $this->func; $class = ""; }
            if (is_object($class))
                return array(false, $this->func);
            if ($this->prefix)
                $class = $this->prefix . $class;

            if (strpos($class, ":")) {
                list($file, $class) = explode(":", $class, 2);
                include_once $file;
            }
            return array($class, $func);
        }
    }
}

if (!function_exists('patterns')) {
    function patterns($prefix) {
        $disp = new Dispatcher();
        for ($i = 1, $k = func_num_args(); $i < $k; $i++) {
            $disp->append(func_get_arg($i), $prefix);
        }
        return $disp;
    }

    function url($regex, $func, $args = false, $method = false) {
        return new UrlMatcher($regex, $func, $args, $method);
    }

    function url_post($regex, $func, $args = false) {
        return url($regex, $func, $args, "POST");
    }

    function url_get($regex, $func, $args = false) {
        return url($regex, $func, $args, "GET");
    }

    function url_delete($regex, $func, $args = false) {
        return url($regex, $func, $args, "DELETE");
    }
}
