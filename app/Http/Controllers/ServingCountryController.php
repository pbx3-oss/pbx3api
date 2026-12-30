<?php

namespace App\Http\Controllers;

use App\Services\Tenant\ServingCountry;
use Illuminate\Http\Request;

class ServingCountryController extends Controller
{
    public function show(ServingCountry $countries)
    {
        $state = $countries->state();
        $state['presets'] = array_values(\Pbx3ServingCountry::presets());

        return response()->json($state);
    }

    public function preview(Request $request, ServingCountry $countries)
    {
        try {
            return response()->json(['config' => $this->resolve($request)]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['country' => [$e->getMessage()]]], 422);
        }
    }

    public function store(Request $request, ServingCountry $countries)
    {
        try {
            $config = $this->resolve($request);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['country' => [$e->getMessage()]]], 422);
        }

        if ($countries->state()['state'] !== 'pending') {
            return response()->json(['message' => 'Only a new instance awaiting country selection can apply an initial country.'], 409);
        }

        try {
            $state = $countries->apply($config);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json($state);
    }

    private function resolve(Request $request): array
    {
        $settings = $request->input('settings', []);
        if ($settings === null) {
            $settings = [];
        }
        if (! is_array($settings)) {
            throw new \InvalidArgumentException('Country settings must be an object.');
        }

        return \Pbx3ServingCountry::resolve($request->input('country'), $settings);
    }
}
