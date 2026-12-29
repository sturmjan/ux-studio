# AI Assistant: add-ons of one site

The plugin is general. What belongs to ONE site (opening hours from a ski-resort system, stock from a warehouse, a booking calendar, a price API) is added by a small file of that site: a mu-plugin, a plugin or the theme's `functions.php`. The add-on registers a **tool** the model can call and **rules** that tell the model when to call it. No change of UX Studio is needed per site.

Add-on tools work only with "Turn on MCP (tool calling)" on, because without it the chat does not call tools at all.

## Register a tool

```php
add_filter( 'uxstudio_ai_assistant_addon_tools', function ( array $tools ): array {
	$tools['lift_status'] = array(
		'label'       => 'Lift status',                    // shown in the admin; default: the name
		'description' => 'Which lifts run right now. Use for "is the lift running?".',
		'parameters'  => array(                            // JSON-schema properties; may be empty
			'lift' => array( 'type' => 'string', 'description' => 'Part of the name.' ),
		),
		'required'    => array(),
		'callback'    => function ( array $arguments ): array {
			$lift = isset( $arguments['lift'] ) ? sanitize_text_field( (string) $arguments['lift'] ) : '';
			return array(
				'open'   => 3,
				'source' => array( 'title' => 'Lift operation', 'url' => home_url( '/lifts/' ) ), // optional, see below
			);
		},
	);
	return $tools;
} );
```

- **Name**: lower case letters, digits and `_`, 3 to 41 characters. The built-in names (`search_content`, `search_faq`, `search_knowledge`, `search_products`, `get_product_details`) cannot be replaced. An invalid entry is skipped, it never breaks the chat.
- **description**: this is what the model reads to decide whether to call the tool. Say what the data is, when to use it and what it does NOT contain.
- **callback**: gets the arguments of the model (sanitise them, they are user-influenced) and returns an array (or a string, or a `WP_Error`). The result is sent to the model as JSON; more than 16,000 bytes is refused (return less, add a parameter that narrows the data).
- **An exception** in the callback gives the model a neutral "data not available" and is written to the PHP error log with the details; the visitor never sees a path or a key.
- **source** (optional) in the result: `title` and `url`. It is listed under the answer in the admin ("Sources") as a current source, so the admin can see the answer came from live data.

## Rules for the model

```php
add_filter( 'uxstudio_ai_assistant_addon_rules', function ( array $rules ): array {
	$rules[] = 'For questions about the current state of the lifts ALWAYS call lift_status first; it beats the articles.';
	return $rules;
} );
```

One sentence per rule. The rules are added to the system prompt only while the site has at least one valid add-on tool, before the "Custom instructions" of the settings.

## Example

`benecko.info` (mu-plugin `benecko-ai-sitour.php`): the tool `sitour_provoz` reads the live SITOUR data the site already downloads for its widget (lifts and slopes in operation today, snow, weather, operating hours, cross-country tracks, services), so the chat answers "does the lift run today?" and "how much snow is there?" from data, not from articles.

## Test

`php tests/ai-addons.php` (runs without WordPress). To see what the model asked for and got, turn on "Log tool calls" in the AI Assistant settings (type "tool" in the error log) and turn it off afterwards.
