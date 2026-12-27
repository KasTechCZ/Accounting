<?php declare(strict_types=1);

namespace App\Core;

use Nette;
use Nette\Application\Routers\RouteList;


final class RouterFactory
{
	use Nette\StaticClass;

	public static function createRouter(): RouteList
	{
		$router = new RouteList;
		$router->addRoute('migrate', 'Migration:default');
		$router->addRoute('mcp', 'Mcp:default');
		$router->addRoute('prihlaseni', 'Sign:in');
		$router->addRoute('registrace', 'Sign:up');
		$router->addRoute('odhlaseni', 'Sign:out');
		$router->addRoute('profil', 'Profile:default');
		$router->addRoute('spolecnosti', 'Company:default');
		$router->addRoute('spolecnosti/nova', 'Company:add');
		$router->addRoute('spolecnosti/<id \d+>/upravit', 'Company:edit');
		$router->addRoute('zakaznici', 'Customer:default');
		$router->addRoute('zakaznici/novy', 'Customer:add');
		$router->addRoute('zakaznici/<id \d+>/upravit', 'Customer:edit');
		$router->addRoute('faktury', 'Invoice:default');
		$router->addRoute('faktury/nova', 'Invoice:add');
		$router->addRoute('faktury/<id \d+>', 'Invoice:detail');
		$router->addRoute('faktury/<id \d+>/upravit', 'Invoice:edit');
		$router->addRoute('objednavky', 'Order:default');
		$router->addRoute('objednavky/nova', 'Order:add');
		$router->addRoute('objednavky/<id \d+>', 'Order:detail');
		$router->addRoute('objednavky/<id \d+>/upravit', 'Order:edit');
		$router->addRoute('naklady', 'Expense:default');
		$router->addRoute('naklady/novy', 'Expense:add');
		$router->addRoute('naklady/vycist', 'Expense:extract');
		$router->addRoute('naklady/<id \d+>', 'Expense:edit');
		$router->addRoute('naklady/<id \d+>/priloha', 'Expense:attachment');
		$router->addRoute('export/faktury', 'Export:invoices');
		$router->addRoute('export/naklady', 'Export:expenses');
		$router->addRoute('faktury/<id \d+>/pdf', 'Invoice:pdf');
		$router->addRoute('dane', 'Tax:default');
		$router->addRoute('dane/dph/<period \d{4}-(?:Q[1-4]|\d{2})>', 'Tax:vat');
		$router->addRoute('dane/dph/<period \d{4}-(?:Q[1-4]|\d{2})>/priznani', 'Tax:vatReturn');
		$router->addRoute('dane/dph/<period \d{4}-(?:Q[1-4]|\d{2})>/kontrolni-hlaseni', 'Tax:controlStatement');
		$router->addRoute('dane/prijmy/<year \d{4}>', 'Tax:income');
		$router->addRoute('vozidla', 'Vehicle:default');
		$router->addRoute('vozidla/nove', 'Vehicle:add');
		$router->addRoute('vozidla/<id \d+>', 'Vehicle:edit');
		$router->addRoute('kniha-jizd', 'Trip:default');
		$router->addRoute('kniha-jizd/nova', 'Trip:add');
		$router->addRoute('kniha-jizd/export', 'Trip:export');
		$router->addRoute('kniha-jizd/<id \d+>', 'Trip:edit');
		$router->addRoute('log-zmen', 'Audit:default');
		$router->addRoute('ares', 'Ares:default');
		$router->addRoute('<presenter>/<action>[/<id>]', 'Home:default');
		return $router;
	}
}
