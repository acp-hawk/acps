//*********************************************************************//
// AlleyCat PhotoStation - Modal System (AJAX-based)
// Handles all modal interactions for cart, images, and checkout
//*********************************************************************//

(function($) {
    'use strict';

    // ===================================================================
    // MODAL CONFIGURATION
    // ===================================================================
    
    var ModalConfig = {
        cart: {
            maxWidth: '95vw',
            maxHeight: '96vh',
            width: '95vw',
            height: '90vh' 
        },
        checkout: {
            fullScreen: true  // Full viewport overlay for checkout
        }
    };

    // ===================================================================
    // GLOBAL MODAL INSTANCE STORAGE
    // ===================================================================
    
    window.ACPS = window.ACPS || {};
    window.ACPS.modals = {};

    window.acpsRefreshAlsoLikeRail = function(modalRoot) {
        var rail = modalRoot ? modalRoot.find('#alsoLikeRail')[0] : document.querySelector('#alsoLikeRail');
        if (!rail) return;

        var preview = modalRoot ? modalRoot.find('.big-preview-stage img')[0] : document.querySelector('.big-preview-stage img');
        var previewSrc = preview ? preview.getAttribute('src') : '';
        var match = previewSrc ? previewSrc.match(/([^/\\]+)\.jpg(?:$|[?#])/i) : null;
        var photoId = match ? match[1].replace(/[^0-9]/g, '') : '';
        if (!photoId) {
            rail.style.display = 'none';
            return;
        }

        var url = '/face_matches_api.php?photo_id=' + encodeURIComponent(photoId) +
            '&p=' + encodeURIComponent(previewSrc) + '&limit=5&_=' + Date.now();

        fetch(url, { credentials: 'same-origin', cache: 'no-store' })
            .then(function(response) { return response.ok ? response.json() : {status:'empty', matches:[]}; })
            .then(function(data) {
                rail.querySelectorAll('.also-like-card').forEach(function(card) { card.remove(); });
                if (!data || data.status !== 'ok' || !Array.isArray(data.matches) || data.matches.length === 0) {
                    rail.style.display = 'none';
                    return;
                }

                rail.style.display = 'flex';
                data.matches.slice(0, 5).forEach(function(match) {
                    var card = document.createElement('button');
                    card.type = 'button';
                    card.className = 'also-like-card';
                    card.setAttribute('aria-label', 'View matching photo #' + match.imageId);

                    var image = document.createElement('img');
                    image.src = match.thumbUrl;
                    image.alt = 'Matching photo #' + match.imageId;
                    card.appendChild(image);

                    if (match.inCart) {
                        var inCart = document.createElement('span');
                        inCart.className = 'also-like-in-cart';
                        inCart.textContent = 'IN CART';
                        card.appendChild(inCart);
                    }

                    var idLabel = document.createElement('span');
                    idLabel.className = 'also-like-id';
                    idLabel.textContent = '#' + match.imageId;
                    card.appendChild(idLabel);

                    card.addEventListener('click', function() {
                        if (window.top && window.top.openCartModal) {
                            window.top.openCartModal(match.modalUrl);
                        } else {
                            window.location.href = match.modalUrl;
                        }
                    });
                    rail.appendChild(card);
                });
            })
            .catch(function() { rail.style.display = 'none'; });
    };

    // ===================================================================
    // CREATE MODAL HTML
    // ===================================================================
    
    function createModal(content, type) {
        var config = ModalConfig[type] || ModalConfig.cart;
        var modalHtml;
        
        if (type === 'checkout' && config.fullScreen) {
            // Full-screen checkout overlay
            modalHtml = 
                '<div class="acps-checkout-overlay">' +
                    '<button class="acps-checkout-close" onclick="closeCheckoutModal(); return false;">×</button>' +
                    '<div class="acps-checkout-content">' +
                        content +
                    '</div>' +
                '</div>';
        } else {
            // Standard modal for cart
            modalHtml = 
                '<div class="acps-modal-overlay">' +
                    '<div class="acps-modal-container" style="max-width:' + config.maxWidth + '; width:' + config.width + '; max-height:' + config.maxHeight + ';">' +
                        '<button class="acps-modal-close" onclick="closeCartModal(); return false;">×</button>' +
                        '<div class="acps-modal-content">' +
                            content +
                        '</div>' +
                    '</div>' +
                '</div>';
        }
        
        return $(modalHtml);
    }

    // ===================================================================
    // CART MODAL FUNCTIONS
    // ===================================================================
    
    /**
     * Opens the cart add/edit modal
     * @param {string} url - URL to cart_add.php with photo parameter
     */
    window.openCartModal = function(url) {
        console.log('[ACPS Modal] Opening cart modal:', url);
        
        // Always use top window's jQuery and body
        var topWindow = window.top || window;
        var $ = topWindow.jQuery;
        
        // Destroy existing modal if present
        if ($('.acps-modal-overlay').length) {
            topWindow.closeCartModal();
        }

        // Show loading state
        var $loadingModal = createModal('<div class="acps-modal-loading">Loading...</div>', 'cart');
        $(topWindow.document.body).append($loadingModal);
        $loadingModal.fadeIn(200);

        // Load content via AJAX
        $.ajax({
            url: url,
            type: 'GET',
            success: function(response) {
                // Remove loading modal
                $loadingModal.remove();
                
                // Create modal with loaded content
                var $modal = createModal(response, 'cart');
                $(topWindow.document.body).append($modal);
                $modal.fadeIn(300);
                
                // Store reference
                topWindow.ACPS.modals.cart = $modal;
                
                // Ensure cart and facial recommendation initialization runs after AJAX insertion
                [100, 400, 900].forEach(function(delay) {
                    setTimeout(function() {
                        if (typeof topWindow.updateSubtotal === 'function') {
                            topWindow.updateSubtotal();
                        }
                        if (typeof topWindow.acpsInitCartModal === 'function') {
                            topWindow.acpsInitCartModal();
                        }
                        if (typeof topWindow.acpsRefreshAlsoLikeRail === 'function') {
                            topWindow.acpsRefreshAlsoLikeRail($modal);
                        }
                    }, delay);
                });
                
                console.log('[ACPS Modal] Cart modal opened');
            },
            error: function(xhr, status, error) {
                console.error('[ACPS Modal] Failed to load cart content:', error);
                $loadingModal.remove();
                alert('Failed to load cart. Please try again.');
            }
        });
    };

    /**
     * Closes the cart modal
     */
    window.closeCartModal = function() {
        console.log('[ACPS Modal] Closing cart modal');
        
        // Always use top window
        var topWindow = window.top || window;
        var $ = topWindow.jQuery;
        
        $('.acps-modal-overlay').fadeOut(300, function() {
            $(this).remove();
            
            // Reload cart sidebar to reflect changes
            if (topWindow.frames && topWindow.frames['cart']) {
                topWindow.frames['cart'].location.reload();
            }
            
            if (topWindow.ACPS && topWindow.ACPS.modals) {
                delete topWindow.ACPS.modals.cart;
            }
        });
    };

    // Handle cart forms from AJAX-inserted modal content at the parent level.
    // Scripts inside the full HTML response may not execute when injected, but
    // the form submission still bubbles to this delegated handler.
    $(document).on('submit', '.acps-modal-content form[name="frmCart"]', function(e) {
        var form = this;
        var submitBtn = form.querySelector('#submitBtn');

        if (form.dataset.submitted === 'true') {
            e.preventDefault();
            return;
        }

        form.dataset.submitted = 'true';
        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Processing...';
        }

        // Let the form POST reach the cart iframe before closeCartModal refreshes it.
        setTimeout(function() {
            window.closeCartModal();
        }, 400);
    });

    // ===================================================================
    // CHECKOUT MODAL FUNCTIONS
    // ===================================================================
    
    /**
     * Opens the checkout modal (pay.php)
     * @param {number} amount - Total amount to charge
     */
    window.openCheckoutModal = function(amount) {
        console.log('[ACPS Modal] Opening checkout modal for amount:', amount);
        
        // Always use top window
        var topWindow = window.top || window;
        var $ = topWindow.jQuery;
        
        // Destroy existing modal if present
        if ($('.acps-checkout-overlay').length) {
            topWindow.closeCheckoutModal();
        }

        var url = 'pay.php?amt=' + amount;

        // Show loading state
        var $loadingModal = createModal('<div class="acps-modal-loading">Loading checkout...</div>', 'checkout');
        $(topWindow.document.body).append($loadingModal);
        $loadingModal.fadeIn(200);

        // Load content via AJAX
        $.ajax({
            url: url,
            type: 'GET',
            success: function(response) {
                // Remove loading modal
                $loadingModal.remove();
                
                // Create modal with loaded content
                var $modal = createModal(response, 'checkout');
                $(topWindow.document.body).append($modal);
                $modal.fadeIn(300);
                
                // Store reference
                topWindow.ACPS.modals.checkout = $modal;
                
                console.log('[ACPS Modal] Checkout modal opened');
            },
            error: function(xhr, status, error) {
                console.error('[ACPS Modal] Failed to load checkout content:', error);
                $loadingModal.remove();
                alert('Failed to load checkout. Please try again.');
            }
        });
    };

    /**
     * Closes the checkout modal
     */
    window.closeCheckoutModal = function() {
        console.log('[ACPS Modal] Closing checkout modal');
        
        // Always use top window
        var topWindow = window.top || window;
        var $ = topWindow.jQuery;
        
        $('.acps-checkout-overlay').fadeOut(300, function() {
            $(this).remove();
            
            // Reload cart sidebar to reflect any updates
            if (topWindow.frames && topWindow.frames['cart']) {
                topWindow.frames['cart'].location.reload();
            }
            
            if (topWindow.ACPS && topWindow.ACPS.modals) {
                delete topWindow.ACPS.modals.checkout;
            }
        });
    };

    // ===================================================================
    // BACKDROP CLICK TO CLOSE
    // ===================================================================
    
    $(document).on('click', '.acps-modal-overlay', function(e) {
        // Only close if clicking the backdrop itself (not the container)
        if (e.target === this) {
            window.closeCartModal();
        }
    });

    // ===================================================================
    // GALLERY IMAGE CLICK HANDLER
    // ===================================================================
    
    /**
     * Handles large image click to open cart modal
     * Attached to gallery images with class .gallery-image-clickable
     */
    $(document).on('click', '.gallery-image-clickable', function(e) {
        e.preventDefault();
        var cartUrl = $(this).data('cart-url');
        if (cartUrl) {
            openCartModal(cartUrl);
        }
    });

    // ===================================================================
    // CART SIDEBAR EDIT HANDLER
    // ===================================================================
    
    /**
     * Legacy function for cart sidebar edit links
     * Maintains compatibility with existing cart.php onclick handlers
     */
    window.editCart = function(url) {
        openCartModal(url);
    };

    // ===================================================================
    // INITIALIZATION
    // ===================================================================
    
    $(document).ready(function() {
        console.log('[ACPS Modal System] Initialized');
        console.log('[ACPS Modal System] jQuery version:', $.fn.jquery);
    });

})(jQuery);
