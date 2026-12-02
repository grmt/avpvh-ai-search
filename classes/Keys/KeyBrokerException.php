<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/** A broker refusal or ambiguous transport failure, never an automatic retry. */
class KeyBrokerException extends \RuntimeException {}
