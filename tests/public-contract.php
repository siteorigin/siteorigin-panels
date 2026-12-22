<?php
/** Check the 2.39 extension surface, including named calls and subclasses. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a disposable site with an administrator.' );
}

$base = dirname( SITEORIGIN_PANELS_BASE_FILE );
foreach ( array( 'seo-compat', 'background-compat', 'rocket' ) as $provider ) {
	require_once $base . '/src/' . $provider . '.php';
}
// The fixture describes the public API, including the values seen by callers
// who omit optional arguments. The two regexes are tested by their captures.
// A question mark after a name marks an optional argument.
$fixtures = getenv( 'SITEORIGIN_TEST_FIXTURES' ) ?: $base . '/tests/fixtures';
$api      = json_decode( file_get_contents( $fixtures . '/2.39-api.json' ), true );
if ( ! is_array( $api ) || count( $api ) !== 49 ) {
	throw new RuntimeException( 'Missing API inventory.' );
}
$checked   = 0;
$classes   = 0;
$functions = 0;
$expect    = static function ( $match, $description ) use ( &$checked ) {
	if ( ! $match ) {
		throw new RuntimeException( 'Incompatible PHP declaration at ' . $description );
	}
	++$checked;
};
$member    = static function ( $declaration, $item ) use ( $expect ) {
	$description = $item->getDeclaringClass()->getName() . '::' . $declaration;
	$expect( $item->isStatic() === ( false !== strpos( $declaration, 'static ' ) ), $description . ' static' );
	$expect( ! $item->isPrivate() && $item->isProtected() === ( 0 === strpos( $declaration, 'protected ' ) ), $description . ' visibility' );
};
foreach ( $api as $name => $contract ) {
	if ( $name === 'SiteOrigin_Panels_Widgets_PostLoop_Helper' && ! class_exists( 'SiteOrigin_Widget' ) ) {
		continue;
	}
	$class = null;
	if ( $name !== '@functions' ) {
		$class = new ReflectionClass( $name );
		$expect( ! $class->isFinal(), $name . ' final' );
		++$classes;
		if ( isset( $contract['parent'] ) ) {
			$expect( $class->isSubclassOf( $contract['parent'] ), $name . ' parent' );
		}
		foreach ( $contract['constants'] ?? array() as $constant ) {
			$expect( defined( $name . '::' . $constant ), $name . '::' . $constant );
		}
		foreach ( $contract['values'] ?? array() as $constant => $value ) {
			$expect( $class->getConstant( $constant ) === $value, $name . '::' . $constant . ' value' );
		}
		$defaults = $class->getDefaultProperties();
		foreach ( $contract['initial'] ?? array() as $key => $value ) {
			$expect( array_key_exists( $key, $defaults ) && $defaults[ $key ] === $value, $name . '::$' . $key . ' initial value' );
		}
		foreach ( $contract['fields'] ?? array() as $declaration ) {
			$parts    = explode( ' ', $declaration );
			$property = $class->getProperty( end( $parts ) );
			$member( $declaration, $property );
			$expect( ! method_exists( $property, 'hasType' ) || ! $property->hasType(), $declaration . ' property type' );
		}
	}
	foreach ( $contract['methods'] as $declaration => $signature ) {
		$parts  = explode( ' ', $declaration );
		$method = end( $parts );
		$call   = $class ? $class->getMethod( $method ) : new ReflectionFunction( $method );
		++$functions;
		$label = $name . '::' . $method;
		if ( $class ) {
			$member( $declaration, $call );
			$expect( ! $call->isFinal() && ! $call->hasReturnType(), $label . ' override' );
		}
		$expect( ! $call->returnsReference(), $label . ' reference return' );
		$params   = $call->getParameters();
		$expected = $signature === '' ? array() : explode( ', ', $signature );
		// An added optional parameter also breaks subclasses with the original
		// signature. PHP exempts constructors from this inheritance check.
		$override = $class && $method !== '__construct';
		$expect( $override ? count( $params ) === count( $expected ) : count( $params ) >= count( $expected ), $label . ' parameter count' );
		foreach ( $params as $index => $param ) {
			if ( ! isset( $expected[ $index ] ) ) {
				$expect( $param->isOptional(), $label . ' added required argument' );
				continue;
			}
			$entry    = $expected[ $index ];
			$optional = substr( $entry, -1 ) === '?';
			$type     = $param->getType();
			$hint     = '';
			if ( $type ) {
				// Named types gained getName() in PHP 7.1. Keep nullable and
				// compound signatures distinct from the original required type.
				if ( method_exists( $type, 'getName' ) ) {
					$hint = ( $type->allowsNull() ? '?' : '' ) . $type->getName();
				} else {
					$hint = (string) $type;
				}
			}
			$actual = ( $hint === '' ? '' : $hint . ' ' ) . ( $param->isPassedByReference() ? '&' : '' ) . $param->getName();
			$expect( rtrim( $entry, '?' ) === $actual, $label . ' ' . $entry );
			$expect( $optional === $param->isOptional() || ( ! $override && ! $optional ), $label . ' ' . $entry . ' optional' );
			if ( $optional ) {
				$key = $method . ' $' . $param->getName();
				$expect( array_key_exists( $key, $contract['defaults'] ) && $param->isDefaultValueAvailable() && $param->getDefaultValue() === $contract['defaults'][ $key ], $label . ' ' . $entry . ' default' );
			}
		}
	}
}
$element = '<Section lang="en" data-note="clouds > rain" hidden>';
$expect( preg_match( SiteOrigin_Panels_Markup_Removal::TAG_PATTERN, $element, $parts ) && $parts[1] === 'Section' && $parts[2] === ' lang="en" data-note="clouds > rain" hidden', 'Element captures' );
$expect( preg_match_all( SiteOrigin_Panels_Markup_Removal::ATTRIBUTE_PATTERN, $parts[2], $attrs ) === 3 && $attrs[1] === array( 'lang', 'data-note', 'hidden' ), 'Attribute captures' );
WP_CLI::success( "$checked PHP declaration checks passed for $classes classes and $functions functions and methods." );
