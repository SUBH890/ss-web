const API = 'api.php';
class ApiRequestError extends Error {}

let chosen = null;
let allProducts = [];
let productLoadFailed = false;
let productLoadError = '';
let checkoutCsrfToken = null;
let checkoutInProgress = false;

const categoryGrid = document.getElementById('categoriesGrid');
const filter = document.getElementById('filter');

async function requestApi(url, name) {
  if (location.protocol === 'file:') {
    throw new ApiRequestError('Open RENDERX through a PHP web server, not as a local file. The API and database require PHP.');
  }

  let response;
  try {
    response = await fetch(url);
  } catch (error) {
    throw new ApiRequestError(`Could not reach the PHP ${name} API. Check that the PHP server is running.`);
  }

  const contentType = response.headers.get('content-type') || '';
  if (!contentType.toLowerCase().includes('application/json')) {
    if (response.status === 503) {
      throw new ApiRequestError('PHP is running, but the backend is not configured. Create config.php and connect the database.');
    }
    throw new ApiRequestError(`The PHP ${name} API returned a non-JSON response (HTTP ${response.status}). Check the server setup.`);
  }

  let result;
  try {
    result = await response.json();
  } catch (error) {
    throw new Error(`The PHP ${name} API returned invalid JSON. Check the PHP error log.`);
  }
  if (!response.ok) {
    throw new ApiRequestError(result.error || `The ${name} request failed (HTTP ${response.status}).`);
  }
  return result;
}

async function loadCategories() {
  try {
    const result = await requestApi(`${API}?action=categories`, 'category');
    if (!Array.isArray(result.categories)) throw new Error('Invalid category response');
    result.categories.forEach((category, index) => {
      const name = esc(category.name);
      categoryGrid.insertAdjacentHTML('beforeend',
        `<a class="cat" href="#catalog" data-cat="${name}"><span class="cat-mark" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="m12 2 9 5-9 5-9-5 9-5Z"/><path d="m3 7 9 5 9-5M3 12l9 5 9-5M3 17l9 5 9-5M12 12v10"/></svg></span><b>${name}</b><small>Explore digital creations</small><span class="cat-index">${String(index + 1).padStart(2, '0')}</span></a>`);
      filter.insertAdjacentHTML('beforeend', `<option value="${name}">${name}</option>`);
    });
    categoryGrid.querySelectorAll('[data-cat]').forEach(link => {
      link.onclick = () => {
        filter.value = link.dataset.cat;
        render();
      };
    });
  } catch (error) {
    const report = error instanceof ApiRequestError ? console.warn : console.error;
    report('Unable to load marketplace categories:', error);
    const message = error instanceof Error ? error.message : 'Categories could not be loaded.';
    categoryGrid.innerHTML = `<p class="empty-state">${esc(message)}</p>`;
  }
}

async function load() {
  try {
    const result = await requestApi(`${API}?action=products`, 'product');
    if (!Array.isArray(result.products)) throw new Error('Invalid product response');
    allProducts = result.products;
  } catch (error) {
    productLoadFailed = true;
    allProducts = [];
    productLoadError = error instanceof Error ? error.message : 'Products could not be loaded.';
    const report = error instanceof ApiRequestError ? console.warn : console.error;
    report('Unable to load marketplace products:', error);
  }
  render();
}

function isOnSale(product) {
  return product.sale_price !== null &&
    product.sale_price !== '' &&
    Number(product.sale_price) < Number(product.price);
}

function render() {
  const query = document.getElementById('search').value.trim().toLowerCase();
  const category = filter.value;
  const products = allProducts.filter(product =>
    (!query || `${product.name} ${product.slug || ''} ${product.description || ''}`.toLowerCase().includes(query)) &&
    (!category || product.category === category)
  );
  const productContainer = document.getElementById('products');

  if (!products.length) {
    productContainer.innerHTML = `<p class="empty-state">${productLoadFailed
      ? esc(productLoadError)
      : 'No products are available yet. Check back soon.'}</p>`;
    return;
  }

  productContainer.innerHTML = products.map(product => {
    const onSale = isOnSale(product);
    const price = Number(onSale ? product.sale_price : product.price).toFixed(2);
    const discount = onSale && Number(product.price) > 0
      ? Math.round((1 - Number(product.sale_price) / Number(product.price)) * 100)
      : 0;
    const preview = product.has_preview_image
      ? `<img src="product-image.php?id=${encodeURIComponent(product.id)}" alt="${esc(product.image_alt || product.name)}">`
      : '';
    const gallery = Array.isArray(product.gallery_images)
      ? product.gallery_images.slice(0, 4).map((url, index) =>
        `<img src="${esc(url)}" alt="${esc(product.image_alt || product.name)} preview ${index + 1}" loading="lazy">`
      ).join('')
      : '';
    const canPurchase = product.purchasable === true;
    const availability = {
      available: 'Available',
      out_of_stock: 'Out of stock',
      coming_soon: 'Coming soon'
    }[product.availability] || 'Unavailable';
    const availabilityText=product.availability==='available'&&!canPurchase
      ?'Purchasing unavailable'
      :availability;
    const buttonLabel = canPurchase ? 'Buy now' :
      product.availability === 'coming_soon' ? 'Coming soon' :
        product.availability === 'out_of_stock' ? 'Out of stock' : 'Purchasing unavailable';
    return `<article class="product">
      <div class="thumb">
        ${preview}
        ${gallery ? `<div class="thumb-gallery" aria-label="Additional product previews">${gallery}</div>` : ''}
        <label>${esc(product.badge || (Number(product.is_featured) ? 'FEATURED' : 'DIGITAL ASSET'))}</label>
        ${discount ? `<span class="discount">${discount}% OFF</span>` : ''}
      </div>
      <div class="pbody">
        <small>${esc(product.category)}</small>
        <h3>${esc(product.name)}</h3>
        <p>${esc(product.short_description || product.description || 'Digital product')}</p>
        <span class="availability ${canPurchase ? '' : 'unavailable'}">${esc(availabilityText)}</span>
        <div class="price">
          <b>${esc(formatPrice(price, product.currency))}${onSale ? `<del>${esc(formatPrice(product.price, product.currency))}</del>` : ''}</b>
          <button type="button" data-id="${esc(product.id)}" ${canPurchase ? '' : 'disabled'}>${esc(buttonLabel)}${canPurchase ? ' <span aria-hidden="true">↗</span>' : ''}</button>
        </div>
      </div>
    </article>`;
  }).join('');

  productContainer.querySelectorAll('[data-id]').forEach(button => {
    button.onclick = () => openBuy(allProducts.find(product => product.id == button.dataset.id));
  });
}

function esc(value = '') {
  return String(value).replace(/[&<>"']/g, character => ({
    '&': '&amp;',
    '<': '&lt;',
    '>': '&gt;',
    '"': '&quot;',
    "'": '&#39;'
  }[character]));
}

function formatPrice(value, currency) {
  return new Intl.NumberFormat('en-US', {
    style: 'currency',
    currency: currency || 'USD'
  }).format(Number(value));
}

function openBuy(product) {
  if (!product || product.purchasable !== true) return;
  chosen = product;
  document.getElementById('buyTitle').textContent = product.name;
  document.getElementById('buyPrice').textContent = formatPrice(
    isOnSale(product) ? product.sale_price : product.price,
    product.currency
  );
  document.getElementById('buyError').textContent = '';
  document.getElementById('pay').textContent = 'Continue to PayPal';
  document.getElementById('pay').disabled = false;
  checkoutInProgress = false;
  document.getElementById('checkout').classList.add('show');
}

function closeCheckout() {
  document.getElementById('checkout').classList.remove('show');
}

document.getElementById('close').onclick = closeCheckout;
document.getElementById('checkout').onclick = event => {
  if (event.target.id === 'checkout') closeCheckout();
};
document.addEventListener('keydown', event => {
  if (event.key === 'Escape') closeCheckout();
});

document.getElementById('pay').onclick = async () => {
  if (checkoutInProgress || !chosen) return;
  const email = document.getElementById('email').value.trim();
  const errorMessage = document.getElementById('buyError');
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
    errorMessage.textContent = 'Enter a valid email address.';
    return;
  }
  checkoutInProgress = true;
  document.getElementById('pay').disabled = true;
  document.getElementById('pay').textContent = 'Connecting to PayPal…';
  errorMessage.textContent = 'Creating secure checkout…';
  try {
    if (!checkoutCsrfToken) {
      const tokenResponse = await fetch(`${API}?action=checkout_token`, {
        credentials: 'same-origin'
      });
      if (!tokenResponse.ok) throw new Error(`Checkout session failed (${tokenResponse.status})`);
      const tokenResult = await tokenResponse.json();
      if (typeof tokenResult.csrf_token !== 'string') throw new Error('Invalid checkout session response');
      checkoutCsrfToken = tokenResult.csrf_token;
    }
    const response = await fetch(`${API}?action=create_order`, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/json',
        'X-Checkout-CSRF': checkoutCsrfToken
      },
      body: JSON.stringify({ product_id: chosen.id, email })
    });
    const result = await response.json();
    if (result.approval_url) {
      location.href = result.approval_url;
    } else if (result.result_url) {
      location.href = result.result_url;
    } else {
      errorMessage.textContent = result.order_reference
        ? `${result.error || 'Checkout could not start.'} Order reference: ${result.order_reference}`
        : result.error || 'Payment gateway is not configured. Contact store support.';
      checkoutInProgress = result.order_reference ? result.retryable !== true : false;
      document.getElementById('pay').disabled = checkoutInProgress;
      document.getElementById('pay').textContent = result.order_reference && result.retryable !== true
        ? 'Contact support before retrying'
        : 'Try checkout again';
    }
  } catch (error) {
    console.error('Checkout request failed:', error);
    errorMessage.textContent = 'Checkout response was interrupted. If payment may have started, contact support before retrying.';
    checkoutInProgress = true;
    document.getElementById('pay').disabled = true;
    document.getElementById('pay').textContent = 'Contact support before retrying';
  }
};

document.getElementById('search').oninput = render;
filter.onchange = render;
const menuButton = document.querySelector('.hamb');
const mainNavigation = document.getElementById('mainNavigation');
menuButton.addEventListener('click', () => {
  const open = mainNavigation.classList.toggle('open');
  menuButton.setAttribute('aria-expanded', String(open));
});
mainNavigation.querySelectorAll('a').forEach(link => {
  link.addEventListener('click', () => {
    mainNavigation.classList.remove('open');
    menuButton.setAttribute('aria-expanded', 'false');
  });
});
document.addEventListener('keydown', event => {
  if (event.key === 'Escape' && mainNavigation.classList.contains('open')) {
    mainNavigation.classList.remove('open');
    menuButton.setAttribute('aria-expanded', 'false');
    menuButton.focus();
  }
});

loadCategories();
load();
