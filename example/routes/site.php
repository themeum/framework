<?php

use Framework\Http\Request;
use Framework\Middlewares\AuthMiddleware;
use Framework\Route;
use Framework\Wordpress\Constants\HookNames;

use function Framework\back;
use function Framework\dd;
use function Framework\redirect;
use function Framework\response;
use function Framework\session;
use function Framework\view;

Route::set_site_namespace('example');

Route::site(function () {
    Route::get('hello/{name}', function (Request $request, string $name) {
        return view('sample', ['name' => Route::site_url('hello', ['name' => $name])]);
    })->where('name', 'slug')->name('hello');

    Route::get('ping', function (Request $request) {
        
        return view('sample', ['name' => 'ping', 'data' => [
            'name' => 'ping',
            'age' => 20,
            'email' => 'ping@example.com',
            'phone' => '1234567890',
            'address' => '123 Main St, Anytown, USA',
            'city' => 'Anytown',
            'state' => 'CA',
            'zip' => '12345',
            'country' => 'USA',
        ]]);
    })->name('ping');

    Route::get('products', function (Request $request) {
        return view('sample', ['name' => 'products'])->partial();
    })->match_page()->name('products');

    Route::post('/cart/add', function (Request $request) {
        $id = $request->int('product_id');
        $quantity = max(1, $request->int('quantity', 1));

        // Dot notation writes into a nested array.
        $current = session("cart.items.{$id}.quantity", 0);
        session()->put("cart.items.{$id}", [
            'product_id' => $id,
            'quantity' => $current + $quantity,
        ]);

        return redirect(Route::site_url('products'))->with('notice', 'Added to your cart.');
    })->template_redirect()->name('cart.add');

    // ->when(): a falsy condition hands the request to the next route, then to WordPress.
    // Try /brands/arden (route), /brands/nope (WordPress 404), and a published page
    // at /brands/arden (WordPress shows the page, the route steps aside).
    Route::get('brands/{slug}', function (Request $request, string $slug) {
        return view('sample', ['name' => 'brand: ' . $slug]);
    })->when(function (array $params, $wp) {
        return get_page_by_path($wp->request) === null
            && in_array($params['slug'], ['arden', 'harlow'], true);
    })->name('listing.brands');

    // Two patterns that match the same URLs: /shop/shoes is a category, /shop/red-sneaker
    // is declined by the category route and falls through to the product route.
    Route::get('shop/{category}', function (Request $request, string $category) {
        return view('sample', ['name' => 'category: ' . $category]);
    })->when(function (array $params) {
        return in_array($params['category'], ['shoes', 'bags'], true);
    })->name('shop.category');

    Route::get('shop/{product}', function (Request $request, string $product) {
        return view('sample', ['name' => 'product: ' . $product]);
    })->when(function (array $params) {
        return in_array($params['product'], ['red-sneaker', 'leather-tote'], true);
    })->name('shop.product');
});