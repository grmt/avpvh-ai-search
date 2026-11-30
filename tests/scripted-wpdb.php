<?php
declare(strict_types=1);

/**
 * A wpdb stand-in that records every query and answers from a script of
 * [regex => value] pairs, so SQL built with %i/%s/%d can be checked as text.
 * Named `wpdb` because production code type-hints \wpdb.
 */
if (!class_exists('wpdb')) {
    class wpdb extends AvpvhTestWpdb {
        /** @var array<int,string> */
        public array $queries = [];
        /** @var array<int,array{0:string,1:array<string,mixed>}> */
        public array $writes = [];
        /** @var array<int,array{0:string,1:mixed}> */
        public array $script = [];

        public function prepare(string $query, ...$args): string {
            if (count($args) === 1 && is_array($args[0])) {
                $args = $args[0];
            }
            foreach ($args as $arg) {
                $query = preg_replace_callback('/%[isd]/', static function (array $match) use ($arg): string {
                    if ($match[0] === '%i') {
                        return '`' . str_replace('`', '``', (string) $arg) . '`';
                    }
                    return $match[0] === '%d' ? (string) (int) $arg : "'" . addslashes((string) $arg) . "'";
                }, $query, 1) ?? $query;
            }
            return $query;
        }

        /** @param mixed $default @return mixed */
        private function answer(string $query, $default) {
            $this->queries[] = $query;
            foreach ($this->script as [$pattern, $value]) {
                if (preg_match($pattern, $query) === 1) {
                    return is_callable($value) ? $value($query) : $value;
                }
            }
            return $default;
        }

        public function get_var(string $query) { return $this->answer($query, null); }
        public function get_row(string $query, $output = ARRAY_A) { return $this->answer($query, null); }
        public function get_results(string $query, $output = ARRAY_A): array { return (array) $this->answer($query, []); }
        public function get_col(string $query): array { return (array) $this->answer($query, []); }
        public function query(string $query) { return $this->answer($query, 1); }
        public function get_charset_collate(): string { return ''; }

        public function insert(string $table, array $data, $format = null): int {
            $this->writes[] = ['insert ' . $table, $data];
            return 1;
        }

        public function replace(string $table, array $data, $format = null): int {
            $this->writes[] = ['replace ' . $table, $data];
            return 1;
        }

        public function delete(string $table, array $where, $format = null): int {
            $this->writes[] = ['delete ' . $table, $where];
            return 1;
        }

        /** @return array<int,string> */
        public function queriesMatching(string $pattern): array {
            return array_values(array_filter($this->queries, static fn(string $query): bool => preg_match($pattern, $query) === 1));
        }
    }
}
