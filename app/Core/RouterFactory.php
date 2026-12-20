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
		$router->addRoute('prihlaseni', 'Sign:in');
		$router->addRoute('registrace', 'Sign:up');
		$router->addRoute('odhlaseni', 'Sign:out');
		$router->addRoute('spolecnosti', 'Company:default');
		$router->addRoute('spolecnosti/nova', 'Company:add');
		$router->addRoute('spolecnosti/<id \d+>/upravit', 'Company:edit');
		$router->addRoute('<presenter>/<action>[/<id>]', 'Home:default');
		return $router;
	}
}
