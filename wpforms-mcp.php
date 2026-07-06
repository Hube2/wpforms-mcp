<?php
/**
	* Plugin Name: WPForms Custom MCP Server
	* Plugin URI: https://github.com/Hube2/wpforms-mcp
	* GitHub Plugin URI: https://github.com/Hube2/wpforms-mcp
	* Description: Exposes a flat list of WPForms abilities directly to AI agents via a custom MCP REST endpoint.
	* Version: 1.0.0
	* Author: John Huebner
	* Author URI: https://github.com/Hube2
	* Requires Plugins: mcp-adapter
	*/
 
/*
	WPForms Custom MCP Server is free software: you can redistribute it and/or modify
	it under the terms of the GNU General Public License as published by
	the Free Software Foundation, either version 2 of the License, or
	any later version.
	
	WPForms Custom MCP Server is distributed in the hope that it will be useful,
	but WITHOUT ANY WARRANTY; without even the implied warranty of
	MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
	GNU General Public License for more details.
	
	You should have received a copy of the GNU General Public License
	along with {Plugin Name}. If not, see http://www.gnu.org/licenses/gpl-2.0.html.
*/

if (!defined('ABSPATH')) {
	exit; // Exit if accessed directly
}

class wpforms_mcp_tools_server {

	/**
	 * Constructor. Hooks into WordPress REST API initialization.
	 */
	public function __construct() {
		add_action('rest_api_init', array($this, 'register_routes'));
	}

	/**
	 * Registers the custom REST route for the MCP server.
	 */
	public function register_routes() {
		register_rest_route('mcp', '/wpforms-tools-server', array(
			'methods'			 => 'POST',
			'callback'			=> array($this, 'server_handler'),
			'permission_callback' => array($this, 'permission_check')
	   ));
	}

	/**
	 * Verifies that the client has the correct permissions.
	 * Requires an Application Password from an administrator account.
	 */
	public function permission_check() {
		return current_user_can('manage_options');
	}

	/**
	 * Main callback for the MCP server route.
	 * Routes the incoming JSON-RPC methods to their respective handlers.
	 */
	public function server_handler(WP_REST_Request $request) {
		$body   = json_decode($request->get_body(), true);
		
		$method = '';
		if (isset($body['method'])) {
			$method = $body['method'];
		}

		$id = null;
		if (isset($body['id'])) {
			$id = $body['id'];
		}

		if ($method === 'tools/list') {
			return $this->handle_tools_list($id);
		}

		if ($method === 'tools/call') {
			return $this->handle_tools_call($id, $body);
		}

		// Handle the initial handshake from the MCP client
		if ($method === 'initialize') {
			return $this->handle_initialize($id, $body);
		}

		// Handle the notification that initialization is complete
		// Notifications do not require an ID or full JSON-RPC response payload
		if ($method === 'notifications/initialized') {
			return rest_ensure_response(new stdClass());
		}

		// Handle basic ping requests used by agents to check server health
		if ($method === 'ping') {
			return rest_ensure_response(array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'result'  => new stdClass()
			));
		}

		return $this->error_response($id, "JSON-RPC method not supported by this custom server.", 400);
	}

	/**
	 * Handles the 'initialize' MCP method.
	 * Tells the AI client what capabilities this server supports.
	 */
	private function handle_initialize($id, $body) {
		return rest_ensure_response(array(
			'jsonrpc' => '2.0',
			'id'	  => $id,
			'result'  => array(
				'protocolVersion' => '2024-11-05',
				'capabilities'	=> array(
					'tools' => new stdClass() // Forces JSON to be {} instead of []
			   ),
				'serverInfo'	  => array(
					'name'	=> 'wpforms-tools-server',
					'version' => '1.0.0'
			   )
		   )
	   ));
	}

	/**
	 * Handles the 'tools/list' MCP method.
	 * Fetches all registered abilities and filters for WPForms.
	 */
	private function handle_tools_list($id) {
		// Use WordPress's internal REST router to fetch all abilities safely
		$abilities_request = new WP_REST_Request('GET', '/wp-abilities/v1/abilities');
		$abilities_response = rest_do_request($abilities_request);
		
		if ($abilities_response->is_error()) {
			return $this->error_response($id, 'Failed to fetch abilities registry.');
		}

		$all_abilities = $abilities_response->get_data();
		$tools = array();

		foreach ($all_abilities as $ability) {
			// Filter ONLY for abilities registered by WPForms
			if (isset($ability['name']) && strpos($ability['name'], 'wpforms/') === 0) {
				
				// MCP tool names only allow A-Z, a-z, 0-9, -, and _
				// We convert "wpforms/create-form" to "wpforms_create-form"
				$mcp_tool_name = str_replace('/', '_', $ability['name']);

				$ability_description = 'WPForms tool';
				if (isset($ability['description'])) {
					$ability_description = $ability['description'];
				}

				$ability_schema = array('type' => 'object', 'properties' => new stdClass());
				if (isset($ability['input_schema']) && is_array($ability['input_schema']) && !empty($ability['input_schema'])) {
					$ability_schema = $ability['input_schema'];
				}

				// Strict JSON Schema enforcement: 'properties' MUST be an object {}, not an array []
				// By casting to (object), we force PHP to encode this as {} even if WPForms returned a sequential array
				if (isset($ability_schema['properties']) && is_array($ability_schema['properties'])) {
					$ability_schema['properties'] = (object) $ability_schema['properties'];
				}

				$tools[] = array(
					'name'		=> $mcp_tool_name,
					'description' => $ability_description,
					'inputSchema' => $ability_schema
			   );
			}
		}

		return rest_ensure_response(array(
			'jsonrpc' => '2.0',
			'id'	  => $id,
			'result'  => array(
				'tools' => $tools
		   )
	   ));
	}

	/**
	 * Handles the 'tools/call' MCP method.
	 * Translates the tool name back to an ability and executes it.
	 */
	private function handle_tools_call($id, $body) {
		$tool_name = '';
		if (isset($body['params']['name'])) {
			$tool_name = $body['params']['name'];
		}

		$args = array();
		if (isset($body['params']['arguments'])) {
			$args = $body['params']['arguments'];
		}

		// Verify this is one of our flattened WPForms tools
		if (strpos($tool_name, 'wpforms_') === 0) {
			
			// SECURITY FIX: Sanitize the tool name to prevent path traversal attacks.
			// Ensure the AI didn't pass malicious characters like "../" in the tool name.
			// We only allow alphanumeric characters, hyphens, and underscores.
			if (!preg_match('/^wpforms_[a-zA-Z0-9_-]+$/', $tool_name)) {
				return $this->error_response($id, "Invalid tool name format. Security violation.", 400);
			}

			// Translate the name back (e.g., "wpforms_create-form" -> "wpforms/create-form")
			$ability_id = 'wpforms/' . substr($tool_name, 8);

			// First, attempt to execute the tool using a POST request (standard for Write abilities)
			$exec_request = new WP_REST_Request('POST', '/wp-abilities/v1/abilities/' . $ability_id . '/run');
			
			// CRITICAL FIX: Simulate a real external JSON request.
			// By passing a raw JSON string and setting the Content-Type, we force the WP REST API 
			// to use its own internal JSON parser, bypassing the strict PHP array/object validation bugs.
			$exec_request->set_header('Content-Type', 'application/json');
			
			// Ensure empty arguments send "{}" instead of "[]"
			$json_body = empty($args) ? '{}' : wp_json_encode($args);
			
			// Some WP endpoints expect the body to be wrapped in {"input": {...}}
			$exec_request->set_body(wp_json_encode(array('input' => json_decode($json_body))));
			
			$exec_response = rest_do_request($exec_request);

			// Handle fallback for Read-only abilities
			if ($exec_response->is_error()) {
				$error_data = $exec_response->as_error();
				$error_message = $error_data->get_error_message();

				// If WordPress complains about the HTTP method, retry as a GET request
				if (strpos($error_message, 'GET method') !== false || $error_data->get_error_code() === 'rest_no_route') {
					$exec_request = new WP_REST_Request('GET', '/wp-abilities/v1/abilities/' . $ability_id . '/run');
					
					// Revert to the stdClass method that successfully worked for GET requests
					$input_param = $args;
					if (empty($input_param)) {
						$input_param = new stdClass();
					}
					$exec_request->set_param('input', $input_param);
					
					$exec_response = rest_do_request($exec_request);
				}
			}

			// Handle Execution Errors (after potential GET fallback)
			if ($exec_response->is_error()) {
				$error_data = $exec_response->as_error();
				return rest_ensure_response(array(
					'jsonrpc' => '2.0',
					'id'	  => $id,
					'result'  => array(
						'isError' => true,
						'content' => array(
							array(
								'type' => 'text',
								'text' => "Execution Error: " . $error_data->get_error_message()
						   )
					   )
				   )
			   ));
			}

			// Handle Execution Success
			return rest_ensure_response(array(
				'jsonrpc' => '2.0',
				'id'	  => $id,
				'result'  => array(
					'content' => array(
						array(
							'type' => 'text',
							'text' => wp_json_encode($exec_response->get_data(), JSON_PRETTY_PRINT)
					   )
				   )
			   )
		   ));
		}

		return $this->error_response($id, "Tool not found or not authorized.", 404);
	}

	/**
	 * Helper function to format JSON-RPC errors.
	 */
	private function error_response($id, $message, $code = 500) {
		return rest_ensure_response(array(
			'jsonrpc' => '2.0',
			'id'	  => $id,
			'error'   => array(
				'code'	=> $code,
				'message' => $message
		   )
	   ));
	}
}

// Initialize the MCP server class
new wpforms_mcp_tools_server();