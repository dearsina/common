<?php


namespace App\Common\ErrorLog;


use App\Common\str;
use App\UI\AgGrid\AgGrid;
use App\UI\Icon;
use App\UI\Table;

/**
 * Class Card
 * @package App\Common\ErrorLog
 */
class Card extends \App\Common\Prototype {
	private $output_to_email;

	/**
	 * Card constructor.
	 *
	 * @param $output_to_email
	 */
	public function __construct($output_to_email)
	{
		parent::__construct();
		$this->output_to_email = $output_to_email;
	}

	/**
	 * @param $a
	 *
	 * @return string
	 */
	public function errorsByType($a)
	{
		return $this->errorBreakdown($a, "title", [[
			"field" => "type_link",
			"header" => "Type",
			"type" => AgGrid::TYPE_HTML,
			"value_field" => "type",
			"flex" => 1,
			"min_width" => 170,
		], [
			"field" => "errors_link",
			"header" => "Errors",
			"type" => AgGrid::TYPE_HTML,
			"value_field" => "errors",
			"filter" => "agNumberColumnFilter",
			"cell_class" => "number-cell",
			"width" => 110,
		]], "Unresolved errors by type", "object-group", "type");
	}

	/**
	 * @param $a
	 *
	 * @return string
	 */
	public function errorsByUser($a)
	{
		return $this->errorBreakdown($a, [
			"created_by",
			"connection_id",
			"anonymous_fingerprint",
			"anonymous_ip",
		], [[
			"field" => "user_link",
			"header" => "User",
			"type" => AgGrid::TYPE_HTML,
			"value_field" => "user",
			"flex" => 1,
			"min_width" => 170,
		], [
			"field" => "errors_link",
			"header" => "Errors",
			"type" => AgGrid::TYPE_HTML,
			"value_field" => "errors",
			"filter" => "agNumberColumnFilter",
			"cell_class" => "number-cell",
			"width" => 110,
		]], "Unresolved errors by user", Icon::get("user"), "user");
	}

	/**
	 * @param $a
	 *
	 * @return string
	 */
	public function errorsByReltable($a)
	{
		return $this->errorBreakdown($a, ["rel_table", "action"], [[
			"field" => "table_link",
			"header" => "Table",
			"type" => AgGrid::TYPE_HTML,
			"value_field" => "table",
			"flex" => 4,
			"min_width" => 120,
		], [
			"field" => "action_link",
			"header" => "Action",
			"type" => AgGrid::TYPE_HTML,
			"value_field" => "action",
			"flex" => 6,
			"min_width" => 140,
		], [
			"field" => "errors_link",
			"header" => "Errors",
			"type" => AgGrid::TYPE_HTML,
			"value_field" => "errors",
			"filter" => "agNumberColumnFilter",
			"cell_class" => "number-cell",
			"flex" => 2,
			"min_width" => 90,
		]], "Unresolved errors by rel_table//action", "table", "route");
	}

	/**
	 * The actual method that builds the errorsBy...() cards.
	 *
	 * @param array      $a
	 * @param            $var
	 * @param array      $columns
	 * @param string     $title
	 * @param string     $icon
	 * @param string     $breakdown
	 *
	 * @return string
	 */
	private function errorBreakdown(array $a, $var, array $columns, string $title, string $icon, string $breakdown)
	{
		extract($a);

		if(!is_array($vars)){
			$vars = [];
		}
		$button = NULL;
		$var_array = [];

		foreach(is_array($var) ? $var : [$var] as $v){
			$var_array[$v] = NULL;
		}

		if(!empty(array_intersect(array_keys($vars), array_keys($var_array)))){
			$button = [
				"title" => "Clear",
				"size" => "s",
				"basic" => true,
				"hash" => [
					"rel_table" => $rel_table,
					"action" => $action,
					"vars" => array_merge($vars, $var_array),
				],
			];
		}

		$grid_id = str::id("error_log_{$breakdown}");
		$request_vars = $vars;
		$request_vars['resolved'] = $action;
		$request_vars['breakdown'] = $breakdown;
		foreach($request_vars as $key => $val){
			if($val === NULL){
				$request_vars[$key] = "NULL";
			}
		}

		$grid = new AgGrid($grid_id);
		$grid->setColumns($columns);
		$grid->setHeight("50vh");
		$grid->setRequest($rel_table, "breakdown", "get_breakdown", $request_vars);

		$card = new \App\UI\Card\Card([
			"header" => [
				"icon" => $icon,
				"title" => $title,
				"button" => $button,
			],
			"body" => [
				"style" => [
					"padding" => 0,
				],
				"html" => $grid->getHtml(),
			],
		]);

		return $card->getHTML();
	}

	/**
	 * @param $a
	 *
	 * @return string
	 * @throws \Exception
	 */
	public function errors($a)
	{
		extract($a);

		if($action == "unresolved"){
			//if you're currently seeing the unresolved
			$icon = [
				"type" => "thick",
				"name" => "virus",
			];
			$button[] = [
				"basic" => true,
				"colour" => "blue",
				"alt" => "View resolved errors",
				"icon" => [
					"type" => "light",
					"name" => "virus",
				],
				"hash" => [
					"rel_table" => $rel_table,
					"action" => "resolved",
					"vars" => $vars,
				],
				"size" => "s",
				"class" => "float-right",
			];
		}
		else {
			//if you're currently seeing the resolved
			$icon = [
				"type" => "light",
				"name" => "virus",
			];
			$button[] = [
				"basic" => true,
				"colour" => "blue",
				"alt" => "View unresolved errors",
				"icon" => [
					"type" => "thick",
					"name" => "virus",
				],
				"hash" => [
					"rel_table" => $rel_table,
					"action" => "unresolved",
					"vars" => $vars,
				],
				"size" => "s",
				"class" => "float-right",
			];
		}

		$button[] = [
			"alt" => "Resolve all these errors...",
			"basic" => true,
			"icon" => "flag-checkered",
			"size" => "small",
			"colour" => "success",
			"hash" => [
				"rel_table" => $rel_table,
				"action" => "resolve_all",
				"vars" => $vars,
			],
			"approve" => [
				"title" => "Batch resolve errors?",
				"message" => "Do you want to batch mark all the errors in this list as resolved?",
			],
			"class" => "float-right",
		];

		$id = str::id("on_demand_table");

		$vars['resolved'] = $action;

		# NULL values have to be translated back to "NULL" strings otherwise they get lost
		foreach($vars as $key => $val){
			if($val === NULL){
				$vars[$key] = "NULL";
			}
		}

		$body = Table::onDemand([
			"id" => $id,
			"hash" => [
				"rel_table" => $rel_table,
				"action" => "get_errors",
				"vars" => $vars,
			],
			"length" => 10,
		]);

		$card = new \App\UI\Card\Card([
			"header" => [
				"icon" => $icon,
				"title" => "Errors",
				"button" => $button,
			],
			"body" => $body,
			"footer" => true,
		]);

		return $card->getHTML();
	}
}
