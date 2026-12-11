<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Resources\Api\V1\ProductoResource;
use App\Models\Categoria;
use App\Models\Producto;
use App\Services\ImageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductoController extends BaseApiController
{
    /**
     * Listado de productos para el catálogo de Flutter.
     * Permite filtrado por búsqueda predictiva, categoría y stock.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Producto::with('categoria')->where('activo', true);

        // Búsqueda por texto (nombre, marca o descripción)
        if ($request->filled('buscar')) {
            $busqueda = trim($request->buscar);
            $query->where(function ($q) use ($busqueda) {
                $q->where('nombre', 'like', "%{$busqueda}%")
                  ->orWhere('marca', 'like', "%{$busqueda}%")
                  ->orWhere('descripcion', 'like', "%{$busqueda}%");
            });
        }

        // Filtro por categoría
        if ($request->filled('id_categoria')) {
            $query->where('id_categoria', $request->id_categoria);
        }

        // Filtro por productos con stock crítico/bajo
        if ($request->boolean('bajo_stock')) {
            $query->whereColumn('stock_actual', '<=', 'stock_minimo');
        }

        // Ordenamiento
        $orden = $request->input('orden', 'nombre');
        $direccion = $request->input('direccion', 'asc');
        if (in_array($orden, ['nombre', 'precio_venta', 'stock_actual'])) {
            $query->orderBy($orden, $direccion === 'desc' ? 'desc' : 'asc');
        } else {
            $query->orderBy('nombre', 'asc');
        }

        // Paginación o lista completa según parámetro per_page
        if ($request->has('page')) {
            $perPage = min((int) $request->input('per_page', 15), 100);
            $productos = $query->paginate($perPage);

            return $this->sendResponse([
                'items' => ProductoResource::collection($productos->items()),
                'paginacion' => [
                    'total' => $productos->total(),
                    'por_pagina' => $productos->perPage(),
                    'pagina_actual' => $productos->currentPage(),
                    'ultima_pagina' => $productos->lastPage(),
                    'tiene_mas_paginas' => $productos->hasMorePages(),
                ],
            ], 'Listado de productos paginado.');
        }

        $productos = $query->get();

        return $this->sendResponse(
            ProductoResource::collection($productos),
            'Catálogo de productos obtenido correctamente.'
        );
    }

    /**
     * Detalle de un producto individual por ID.
     */
    public function show(int $id): JsonResponse
    {
        $producto = Producto::with('categoria')->find($id);

        if (! $producto) {
            return $this->sendError('El producto solicitado no fue encontrado.', [], 404);
        }

        return $this->sendResponse(
            new ProductoResource($producto),
            'Detalle del producto obtenido con éxito.'
        );
    }

    /**
     * Verificar disponibilidad de stock para el carrito de compras en Flutter.
     */
    public function verificarStock(Request $request): JsonResponse
    {
        $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.id_producto' => ['required', 'integer', 'exists:productos,id_producto'],
            'items.*.cantidad' => ['required', 'integer', 'min:1'],
        ]);

        $resultados = [];
        $hayDisponibilidad = true;

        foreach ($request->items as $item) {
            $producto = Producto::find($item['id_producto']);
            $suficiente = $producto && ($producto->stock_actual >= $item['cantidad']);

            if (! $suficiente) {
                $hayDisponibilidad = false;
            }

            $resultados[] = [
                'id_producto' => $producto->id_producto,
                'nombre' => $producto->nombre,
                'stock_disponible' => $producto->stock_actual,
                'cantidad_solicitada' => (int) $item['cantidad'],
                'disponible' => $suficiente,
            ];
        }

        return $this->sendResponse([
            'disponibilidad_total' => $hayDisponibilidad,
            'items' => $resultados,
        ], $hayDisponibilidad ? 'Todos los productos tienen existencias suficientes.' : 'Uno o más productos no cuentan con stock suficiente.');
    }

    /**
     * Registrar un nuevo producto desde Flutter (con imagen opcional).
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'nombre' => ['required', 'string', 'max:100'],
            'precio_venta' => ['required', 'numeric', 'min:0'],
            'stock_actual' => ['nullable', 'integer', 'min:0'],
            'stock_minimo' => ['nullable', 'integer', 'min:0'],
            'descripcion' => ['nullable', 'string', 'max:500'],
            'marca' => ['nullable', 'string', 'max:100'],
        ]);

        $idCategoria = $request->input('id_categoria');
        if (! $idCategoria && $request->filled('categoria')) {
            $cat = Categoria::where('nombre', trim($request->input('categoria')))->first();
            $idCategoria = $cat?->id_categoria;
        }
        if (! $idCategoria) {
            $idCategoria = Categoria::value('id_categoria') ?? 1;
        }

        $imagen = null;
        if ($request->hasFile('imagen')) {
            $imagen = ImageService::processToBase64($request->file('imagen'), 600, 600, 82);
        } elseif ($request->filled('imagen') && str_starts_with((string) $request->input('imagen'), 'data:image/')) {
            $imagen = $request->input('imagen');
        }

        $producto = Producto::create([
            'nombre' => trim($request->input('nombre')),
            'id_categoria' => $idCategoria,
            'marca' => $request->input('marca'),
            'stock_actual' => (int) $request->input('stock_actual', 0),
            'stock_minimo' => (int) $request->input('stock_minimo', 3),
            'precio_venta' => (float) $request->input('precio_venta', 0),
            'descripcion' => $request->input('descripcion'),
            'imagen' => $imagen,
            'activo' => $request->boolean('activo', true),
        ]);

        $producto->load('categoria');

        return $this->sendResponse(
            new ProductoResource($producto),
            'Producto registrado exitosamente.',
            201
        );
    }

    /**
     * Actualizar producto e imagen desde Flutter.
     */
    public function update(int $id, Request $request): JsonResponse
    {
        $producto = Producto::find($id);
        if (! $producto) {
            return $this->sendError('El producto no existe.', [], 404);
        }

        $data = [];
        if ($request->filled('nombre')) {
            $data['nombre'] = trim($request->input('nombre'));
        }
        if ($request->has('precio_venta')) {
            $data['precio_venta'] = (float) $request->input('precio_venta');
        }
        if ($request->has('stock_actual')) {
            $data['stock_actual'] = (int) $request->input('stock_actual');
        }
        if ($request->has('stock_minimo')) {
            $data['stock_minimo'] = (int) $request->input('stock_minimo');
        }
        if ($request->has('descripcion')) {
            $data['descripcion'] = $request->input('descripcion');
        }
        if ($request->has('marca')) {
            $data['marca'] = $request->input('marca');
        }
        if ($request->filled('id_categoria')) {
            $data['id_categoria'] = (int) $request->input('id_categoria');
        } elseif ($request->filled('categoria')) {
            $cat = Categoria::where('nombre', trim($request->input('categoria')))->first();
            if ($cat) {
                $data['id_categoria'] = $cat->id_categoria;
            }
        }

        if ($request->hasFile('imagen')) {
            $data['imagen'] = ImageService::processToBase64($request->file('imagen'), 600, 600, 82);
        } elseif ($request->filled('imagen') && str_starts_with((string) $request->input('imagen'), 'data:image/')) {
            $data['imagen'] = $request->input('imagen');
        }

        $producto->update($data);
        $producto->load('categoria');

        return $this->sendResponse(
            new ProductoResource($producto),
            'Producto actualizado exitosamente.'
        );
    }

    /**
     * Activar o desactivar un producto.
     */
    public function toggle(int $id): JsonResponse
    {
        $producto = Producto::find($id);
        if (! $producto) {
            return $this->sendError('El producto no existe.', [], 404);
        }

        $producto->activo = ! $producto->activo;
        $producto->save();

        return $this->sendResponse(
            new ProductoResource($producto->load('categoria')),
            $producto->activo ? 'Producto activado.' : 'Producto desactivado.'
        );
    }

    /**
     * Eliminar un producto.
     */
    public function destroy(int $id): JsonResponse
    {
        $producto = Producto::find($id);
        if (! $producto) {
            return $this->sendError('El producto no existe.', [], 404);
        }

        try {
            $producto->delete();
            return $this->sendResponse([], 'Producto eliminado exitosamente.');
        } catch (\Throwable $e) {
            return $this->sendError('No se puede eliminar porque tiene movimientos asociados.', [], 409);
        }
    }
}