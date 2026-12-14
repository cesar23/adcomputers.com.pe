// Versión del gestor de backend
const VERSION_FRONT_GESTOR = '2.0.0';

// =============================================
// CONFIGURACIÓN: agrega o quita accesos aquí
// =============================================
// icon: clase de Dashicons (https://developer.wordpress.org/resource/dashicons/)
// label: texto visible
// href: destino del enlace
const ADMIN_MENU_ITEMS = [
    { icon: 'dashicons-arrow-left-alt2', label: 'Ir panel admin', href: '/wp-admin' },
    { icon: 'dashicons-cart',            label: 'Productos',        href: '/wp-admin/edit.php?post_type=product' },
    { icon: 'dashicons-list-view',       label: 'Pedidos',          href: '/wp-admin/edit.php?post_type=shop_order' },
    // { icon: 'dashicons-layout',          label: 'Blocks',           href: '/wp-admin/edit.php?post_type=blocks' },
    // Ejemplo para agregar más:
    // { icon: 'dashicons-admin-users', label: 'Usuarios', href: '/wp-admin/users.php' },
];

/**
 * Carga la hoja de estilos de Dashicons si no está ya presente en el frontend.
 * (En el admin de WordPress ya viene cargada por defecto).
 */
const ensureDashicons = () => {
    if (!document.getElementById('dashicons-css-gestor')) {
        const link = document.createElement('link');
        link.id = 'dashicons-css-gestor';
        link.rel = 'stylesheet';
        link.href = '/wp-includes/css/dashicons.min.css';
        document.head.appendChild(link);
    }
};

/**
 * Si estamos dentro de una página de producto individual (existe el botón
 * "add-to-cart" con el ID del producto en su value), devuelve el item para
 * editar ese producto directamente en el admin. Si no existe, devuelve null.
 * @returns {Object|null} item { icon, label, href } o null si no aplica
 */
const getEditProductItem = () => {
    const boton = document.querySelector('.product-main button[name="add-to-cart"]');

    if (!boton) return null;

    const productId = boton.value;

    if (!productId) return null;

    return {
        icon: 'dashicons-edit',
        label: 'Editar producto',
        href: `/wp-admin/post.php?post=${productId}&action=edit`,
    };
};

/**
 * Crea el menú flotante de accesos rápidos al admin.
 * @param {Array} items - Lista de items { icon, label, href }
 */
const createAdminQuickNav = (items) => {
    ensureDashicons();

    // Contenedor principal
    const container = document.createElement('div');
    container.id = 'admin-quick-nav';

    // Botón disparador (ícono de WordPress)
    const trigger = document.createElement('button');
    trigger.id = 'admin-quick-nav-trigger';
    trigger.type = 'button';
    trigger.setAttribute('aria-label', 'Abrir panel de accesos rápidos');
    trigger.innerHTML = '<span class="dashicons dashicons-dashboard"></span>';

    // Lista de accesos
    const menu = document.createElement('ul');
    menu.id = 'admin-quick-nav-menu';

    items.forEach(({ icon, label, href }) => {
        const li = document.createElement('li');
        const a = document.createElement('a');
        a.href = href;
        a.innerHTML = `<span class="dashicons ${icon}"></span><span class="admin-quick-nav-label">${label}</span>`;
        li.appendChild(a);
        menu.appendChild(li);
    });

    // Permitir abrir/cerrar también con click (útil en móviles/táctil)
    trigger.addEventListener('click', () => {
        container.classList.toggle('is-open');
    });

    // Cerrar si se hace click fuera del menú
    document.addEventListener('click', (e) => {
        if (!container.contains(e.target)) {
            container.classList.remove('is-open');
        }
    });

    container.appendChild(trigger);
    container.appendChild(menu);
    document.body.appendChild(container);
};

// Inicializa el script cuando el DOM está listo
document.addEventListener('DOMContentLoaded', function () {
    console.log(`VERSION_FRONT_GESTOR : ${VERSION_FRONT_GESTOR}`);

    try {
        // Si no encontramos la clase wp-admin (estamos en el frontend), mostramos el menú
        if (!document.querySelector('.wp-admin')) {
            // Copiamos los items base y le sumamos los dinámicos que apliquen
            const items = [...ADMIN_MENU_ITEMS];

            const editProductItem = getEditProductItem();
            if (editProductItem) {
                items.push(editProductItem);
            }

            createAdminQuickNav(items);
        }
    } catch (e) {
        console.error('#####################################');
        console.error('############## Error ################');
        console.error('### file: front-end-gestor.js ########');
        console.error('#####################################');
        console.error(e);
    }
});
