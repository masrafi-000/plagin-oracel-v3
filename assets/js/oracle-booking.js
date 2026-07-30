(function () {
  document.addEventListener('DOMContentLoaded', function () {
    var form = document.getElementById('booking-form');
    if (!form) return;

    var steps = Array.prototype.slice.call(form.querySelectorAll('.booking-step'))
      .sort(function (a, b) { return parseInt(a.dataset.step, 10) - parseInt(b.dataset.step, 10); });

    var indicators = document.querySelectorAll('#booking-progress .step-indicator');
    var labels      = document.querySelectorAll('#booking-progress .step-label');
    var connectors   = document.querySelectorAll('#booking-progress .step-connector');
    var backBtn      = document.getElementById('booking-back');
    var nextBtn      = document.getElementById('booking-next');
    var btnLabel     = nextBtn.querySelector('.ob-btn-label');
    var btnArrow     = nextBtn.querySelector('.ob-btn-arrow');
    var btnSpinner   = nextBtn.querySelector('.ob-btn-spinner');
    var errorBox     = document.getElementById('ob-form-error');
    var overlay      = document.getElementById('ob-success-overlay');
    var successClose = document.getElementById('ob-success-close');
    var successRef    = overlay.querySelector('.ob-success-ref');

    var current = 0;
    var lastStep = steps.length - 1;
    var autoCloseTimer = null;

    /* ---------------------------------------------------------------
     * Journey map: address autocomplete (Nominatim) + route (OSRM),
     * drawn as a red line between the pickup and destination markers.
     * Both markers use a proper location-pin SVG icon, red fill.
     * ------------------------------------------------------------- */
    var JOURNEY_STEP_INDEX = 1;
    var map, pickupMarker, destMarker, routeLine;
    var pickupPoint = null, destPoint = null;
    var mapInitialised = false;

    function pinIcon() {
      var svg =
        '<svg class="ob-map-pin" width="34" height="44" viewBox="0 0 34 44" xmlns="http://www.w3.org/2000/svg">' +
          '<path d="M17 1C8.7 1 2 7.7 2 16c0 11 15 27 15 27s15-16 15-27C32 7.7 25.3 1 17 1z" fill="#e03131" stroke="#0b0b0d" stroke-width="1.5"/>' +
          '<circle cx="17" cy="16" r="6.5" fill="#fff"/>' +
        '</svg>';
      return L.divIcon({
        className: '',
        html: svg,
        iconSize: [34, 44],
        iconAnchor: [17, 44],
        popupAnchor: [0, -40]
      });
    }

    function initMap() {
      if (mapInitialised || typeof L === 'undefined') return;
      var mapEl = document.getElementById('ob-map');
      if (!mapEl) return;
      mapInitialised = true;

      map = L.map(mapEl, { attributionControl: true, zoomControl: true }).setView([51.509, -0.118], 6);
      L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; OpenStreetMap contributors'
      }).addTo(map);
    }

    function setPoint(type, lat, lng, label) {
      initMap();
      var latlng = [parseFloat(lat), parseFloat(lng)];

      if (type === 'pickup') {
        pickupPoint = latlng;
        if (pickupMarker) map.removeLayer(pickupMarker);
        pickupMarker = L.marker(latlng, { icon: pinIcon() }).addTo(map).bindPopup('Pickup: ' + label);
      } else {
        destPoint = latlng;
        if (destMarker) map.removeLayer(destMarker);
        destMarker = L.marker(latlng, { icon: pinIcon() }).addTo(map).bindPopup('Drop-off: ' + label);
      }

      if (pickupPoint && destPoint) {
        drawRoute();
      } else {
        map.setView(latlng, 12);
      }
    }

    function drawRoute() {
      if (!pickupPoint || !destPoint) return;
      var url = 'https://router.project-osrm.org/route/v1/driving/' +
        pickupPoint[1] + ',' + pickupPoint[0] + ';' + destPoint[1] + ',' + destPoint[0] +
        '?overview=full&geometries=geojson';

      fetch(url)
        .then(function (res) { return res.json(); })
        .then(function (json) {
          if (routeLine) { map.removeLayer(routeLine); routeLine = null; }

          var bounds;
          if (json.routes && json.routes[0]) {
            var route = json.routes[0];
            var coords = route.geometry.coordinates.map(function (c) { return [c[1], c[0]]; });
            routeLine = L.polyline(coords, { color: '#e03131', weight: 4, opacity: 0.9 }).addTo(map);
            bounds = routeLine.getBounds();
            updateSummary(route.distance, route.duration);
          } else {
            routeLine = L.polyline([pickupPoint, destPoint], { color: '#e03131', weight: 4, opacity: 0.9, dashArray: '6 6' }).addTo(map);
            bounds = routeLine.getBounds();
          }
          map.fitBounds(bounds, { padding: [30, 30] });
        })
        .catch(function () {
          if (routeLine) { map.removeLayer(routeLine); }
          routeLine = L.polyline([pickupPoint, destPoint], { color: '#e03131', weight: 4, opacity: 0.9, dashArray: '6 6' }).addTo(map);
          map.fitBounds(routeLine.getBounds(), { padding: [30, 30] });
        });
    }

    var lastDistanceMiles = 0;

    function updateSummary(distanceMeters, durationSeconds) {
      var summary = document.getElementById('ob-map-summary');
      var distEl = document.getElementById('ob-distance-value');
      var durEl = document.getElementById('ob-duration-value');
      if (!summary) return;
      var miles = distanceMeters / 1609.34;
      var mins = Math.round(durationSeconds / 60);
      var hrs = Math.floor(mins / 60);
      var remMins = mins % 60;
      distEl.textContent = miles.toFixed(1) + ' mi';
      durEl.textContent = hrs > 0 ? (hrs + 'h ' + remMins + 'm') : (mins + ' min');
      summary.classList.remove('hidden');

      lastDistanceMiles = miles;
      recalcFare();
    }

    /* ---------------------------------------------------------------
     * Fare calculation: distance (miles) x selected vehicle's per-mile
     * rate = base fare. Any selected airport add-ons are flat charges
     * added on top of that to produce the total.
     * ------------------------------------------------------------- */
    function getSelectedRate() {
      var checked = document.querySelector('.ob-vehicle-radio:checked');
      return checked ? parseFloat(checked.dataset.rate) || 0 : 0;
    }

    function getSelectedAddonsTotal() {
      var boxes = document.querySelectorAll('.ob-addon-checkbox:checked');
      var total = 0;
      boxes.forEach(function (b) { total += parseFloat(b.dataset.price) || 0; });
      return total;
    }

    function recalcFare() {
      var fareSummary = document.getElementById('ob-fare-summary');
      if (!fareSummary || lastDistanceMiles <= 0) return;

      var rate = getSelectedRate();
      var base = lastDistanceMiles * rate;
      var addonsTotal = getSelectedAddonsTotal();
      var total = base + addonsTotal;

      document.getElementById('ob-fare-base').textContent = '£' + base.toFixed(2);
      document.getElementById('ob-fare-addons').textContent = '£' + addonsTotal.toFixed(2);
      document.getElementById('ob-fare-addons-row').classList.toggle('hidden', addonsTotal <= 0);
      document.getElementById('ob-fare-total').textContent = '£' + total.toFixed(2);
      fareSummary.classList.remove('hidden');

      document.getElementById('ob-distance-miles').value = lastDistanceMiles.toFixed(2);
      document.getElementById('ob-base-fare').value = base.toFixed(2);
      document.getElementById('ob-addons-total').value = addonsTotal.toFixed(2);
      document.getElementById('ob-total-price').value = total.toFixed(2);
    }

    document.addEventListener('change', function (e) {
      if (e.target.classList && (e.target.classList.contains('ob-vehicle-radio') || e.target.classList.contains('ob-addon-checkbox'))) {
        recalcFare();
      }
    });

    function debounce(fn, delay) {
      var timer;
      return function () {
        var args = arguments, ctx = this;
        clearTimeout(timer);
        timer = setTimeout(function () { fn.apply(ctx, args); }, delay);
      };
    }

    // Rough bounding box covering the whole UK (incl. Scottish islands),
    // combined with countrycodes=gb so every suggestion returned is a real
    // UK location. Selecting from the list is what marks a field "valid" —
    // free typing without picking a suggestion is treated as invalid.
    var UK_VIEWBOX = '-8.65,60.86,1.77,49.82';
    var pickupValid = false, destValid = false;

    // Returns true once the Google Maps JS API (Places library) has actually
    // finished loading. Until then (or if no API key is configured in
    // Bookings -> Maps Settings) autocomplete quietly falls back to the
    // old Nominatim search below, so the form still works either way.
    function gmapsAvailable() {
      return !!(window.oracleBooking && oracleBooking.gmapsReady && window.google && google.maps && google.maps.places);
    }

    function setupAutocomplete(inputId, listId, latId, lngId, pointType) {
      var input = document.getElementById(inputId);
      var list  = document.getElementById(listId);
      var latInput = document.getElementById(latId);
      var lngInput = document.getElementById(lngId);
      if (!input || !list) return;

      var currentResults = [];
      var autocompleteService = null;
      var placesService = null;
      var sessionToken = null;

      function markValid(isValid) {
        if (pointType === 'pickup') pickupValid = isValid; else destValid = isValid;
        input.classList.toggle('ob-input-invalid', !isValid && input.dataset.touched === '1');
      }

      function hideList() {
        list.classList.add('hidden');
        list.innerHTML = '';
      }

      function renderEmpty() {
        hideList();
        var empty = document.createElement('li');
        empty.textContent = 'No UK location found for "' + input.value.trim() + '"';
        empty.className = 'ob-suggestion-empty';
        list.appendChild(empty);
        list.classList.remove('hidden');
      }

      // ---- Nominatim (fallback path, used only when Google Maps isn't set up) ----
      function renderNominatimResults(results) {
        currentResults = results;
        list.innerHTML = '';
        if (!results.length) { renderEmpty(); return; }
        results.forEach(function (r) {
          var li = document.createElement('li');
          li.textContent = r.display_name;
          li.addEventListener('click', function () {
            input.value = r.display_name;
            latInput.value = r.lat;
            lngInput.value = r.lon;
            markValid(true);
            hideList();
            setPoint(pointType, r.lat, r.lon, r.display_name);
          });
          list.appendChild(li);
        });
        list.classList.remove('hidden');
      }

      function searchNominatim(query) {
        var url = 'https://nominatim.openstreetmap.org/search?format=json&addressdetails=1&limit=10' +
          '&countrycodes=gb&bounded=1&viewbox=' + UK_VIEWBOX + '&q=' + encodeURIComponent(query);
        fetch(url, { headers: { 'Accept': 'application/json' } })
          .then(function (res) { return res.json(); })
          .then(renderNominatimResults)
          .catch(function () { hideList(); });
      }

      // ---- Google Places (primary path) ----
      // Deliberately no "types" restriction: leaving it unset is what makes
      // Places return a mix of street addresses AND named places (airport
      // terminals, stations, landmarks, business names) in the same list —
      // restricting to e.g. "address" would hide things like "Heathrow
      // Terminal 5". componentRestrictions keeps every result inside the UK.
      function renderGoogleResults(predictions) {
        currentResults = predictions || [];
        list.innerHTML = '';
        if (!predictions || !predictions.length) { renderEmpty(); return; }
        predictions.forEach(function (p) {
          var li = document.createElement('li');
          li.textContent = p.description;
          li.addEventListener('click', function () {
            input.value = p.description;
            hideList();
            resolveGooglePlace(p.place_id);
          });
          list.appendChild(li);
        });
        list.classList.remove('hidden');
      }

      function resolveGooglePlace(placeId) {
        if (!placesService) placesService = new google.maps.places.PlacesService(document.createElement('div'));
        var tokenForRequest = sessionToken;
        placesService.getDetails({
          placeId: placeId,
          fields: ['geometry', 'name', 'formatted_address'],
          sessionToken: tokenForRequest
        }, function (place, status) {
          sessionToken = null; // token is spent once details are fetched; a fresh one is made on next input
          if (status === google.maps.places.PlacesServiceStatus.OK && place && place.geometry && place.geometry.location) {
            var lat = place.geometry.location.lat();
            var lng = place.geometry.location.lng();
            latInput.value = lat;
            lngInput.value = lng;
            markValid(true);
            setPoint(pointType, lat, lng, input.value);
          } else {
            markValid(false);
          }
        });
      }

      // Major UK airports that have multiple named terminals. When the typed
      // query matches one of these, Google's plain "Heathrow" query usually
      // ranks the single main airport entity at the top and pushes the
      // individual terminals (Heathrow Terminal 2, 3, 4, 5...) further down
      // or off the (short) predictions list entirely. To make sure every
      // terminal actually shows up, a second predictions request is fired
      // for "<query> terminal" and merged into the same list.
      var AIRPORT_KEYWORDS = [
        'heathrow', 'gatwick', 'stansted', 'luton', 'london city',
        'manchester airport', 'birmingham airport', 'edinburgh airport',
        'glasgow airport', 'bristol airport', 'east midlands airport',
        'newcastle airport', 'liverpool airport'
      ];

      function looksLikeAirportQuery(q) {
        var lower = q.toLowerCase();
        if (lower.indexOf('terminal') !== -1) return false; // already specific
        return AIRPORT_KEYWORDS.some(function (k) { return lower.indexOf(k) !== -1; });
      }

      function mergePredictions(a, b) {
        var seen = {}, merged = [];
        a.concat(b).forEach(function (p) {
          if (!seen[p.place_id]) { seen[p.place_id] = true; merged.push(p); }
        });
        return merged;
      }

      function searchGoogle(query) {
        if (!autocompleteService) autocompleteService = new google.maps.places.AutocompleteService();
        if (!sessionToken) sessionToken = new google.maps.places.AutocompleteSessionToken();

        autocompleteService.getPlacePredictions({
          input: query,
          sessionToken: sessionToken,
          componentRestrictions: { country: 'gb' }
        }, function (predictions, status) {
          var base = (status === google.maps.places.PlacesServiceStatus.OK && predictions) ? predictions : [];

          if (!looksLikeAirportQuery(query)) {
            renderGoogleResults(base);
            return;
          }

          autocompleteService.getPlacePredictions({
            input: query + ' terminal',
            sessionToken: sessionToken,
            componentRestrictions: { country: 'gb' }
          }, function (termPredictions, termStatus) {
            var terms = (termStatus === google.maps.places.PlacesServiceStatus.OK && termPredictions) ? termPredictions : [];
            renderGoogleResults(mergePredictions(base, terms));
          });
        });
      }

      var search = debounce(function (query) {
        if (!query || query.length < 3) { hideList(); return; }
        if (gmapsAvailable()) {
          searchGoogle(query);
        } else {
          searchNominatim(query);
        }
      }, 300);

      input.addEventListener('input', function () {
        input.dataset.touched = '1';
        latInput.value = '';
        lngInput.value = '';
        markValid(false);
        search(input.value.trim());
      });
      input.addEventListener('blur', function () {
        // Give the click on a suggestion time to register before validating.
        setTimeout(function () {
          if (!latInput.value && input.value.trim()) markValid(false);
        }, 150);
      });
      input.addEventListener('focus', function () {
        if (currentResults.length) list.classList.remove('hidden');
      });
      document.addEventListener('click', function (e) {
        if (e.target !== input && !list.contains(e.target)) hideList();
      });
    }

    setupAutocomplete('ob-pickup-address', 'ob-pickup-suggestions', 'ob-pickup-lat', 'ob-pickup-lng', 'pickup');
    setupAutocomplete('ob-destination-address', 'ob-destination-suggestions', 'ob-destination-lat', 'ob-destination-lng', 'destination');

    // Return date/time: only relevant (and only shown/required) when the
    // customer picks "Return" as the Journey Type. Everything else about
    // the step stays exactly as it was.
    var journeyTypeSelect = document.getElementById('ob-journey-type');
    var returnDateWrap = document.getElementById('ob-return-date-wrap');
    var returnTimeWrap = document.getElementById('ob-return-time-wrap');
    var returnDateInput = document.getElementById('ob-return-date');
    var returnTimeInput = document.getElementById('ob-return-time');

    function toggleReturnFields() {
      var isReturn = journeyTypeSelect && journeyTypeSelect.value === 'return';
      if (returnDateWrap) returnDateWrap.classList.toggle('hidden', !isReturn);
      if (returnTimeWrap) returnTimeWrap.classList.toggle('hidden', !isReturn);
      if (returnDateInput) {
        returnDateInput.required = isReturn;
        if (!isReturn) returnDateInput.value = '';
      }
      if (returnTimeInput) {
        returnTimeInput.required = isReturn;
        if (!isReturn) returnTimeInput.value = '';
      }
    }

    if (journeyTypeSelect) {
      journeyTypeSelect.addEventListener('change', toggleReturnFields);
      toggleReturnFields();
    }

    function showError(msg) {
      errorBox.textContent = msg;
      errorBox.classList.remove('hidden');
    }
    function clearError() {
      errorBox.classList.add('hidden');
      errorBox.textContent = '';
    }

    function validateStep(index) {
      var step = steps[index];
      var fields = step.querySelectorAll('input, select, textarea');
      for (var i = 0; i < fields.length; i++) {
        var f = fields[i];
        if (!f.checkValidity()) {
          f.reportValidity();
          return false;
        }
      }

      if (index === JOURNEY_STEP_INDEX) {
        var pickupInput = document.getElementById('ob-pickup-address');
        var destInput = document.getElementById('ob-destination-address');
        if (pickupInput) pickupInput.dataset.touched = '1';
        if (destInput) destInput.dataset.touched = '1';
        if (!pickupValid) {
          if (pickupInput) pickupInput.classList.add('ob-input-invalid');
          showError('Please select a valid UK pickup address from the suggestions.');
          return false;
        }
        if (!destValid) {
          if (destInput) destInput.classList.add('ob-input-invalid');
          showError('Please select a valid UK destination address from the suggestions.');
          return false;
        }
      }
      return true;
    }

    function renderStep() {
      steps.forEach(function (step, i) {
        var isActive = i === current;
        step.classList.toggle('active', isActive);
        step.style.display = isActive ? 'grid' : 'none';
      });
      indicators.forEach(function (el, i) {
        el.classList.toggle('border-gold', i <= current);
        el.classList.toggle('bg-gold', i === current);
        el.classList.toggle('text-ink', i === current);
        el.classList.toggle('text-muted-foreground', i !== current);
        el.classList.toggle('border-white/20', i > current);
      });
      labels.forEach(function (el, i) {
        el.classList.toggle('text-gold', i <= current);
        el.classList.toggle('text-muted-foreground', i > current);
      });
      connectors.forEach(function (el, i) {
        el.classList.toggle('bg-gold', i < current);
        el.classList.toggle('bg-white/10', i >= current);
      });
      backBtn.disabled = current === 0;
      btnLabel.textContent = current === lastStep ? 'Confirm Booking' : 'Continue';
      clearError();

      if (current === JOURNEY_STEP_INDEX) {
        initMap();
        setTimeout(function () {
          if (map) {
            map.invalidateSize();
            if (pickupPoint && destPoint) {
              map.fitBounds((routeLine || L.polyline([pickupPoint, destPoint])).getBounds(), { padding: [30, 30] });
            }
          }
        }, 60);
      }
    }

    backBtn.addEventListener('click', function () {
      if (current > 0) {
        current--;
        renderStep();
      }
    });

    function setLoading(isLoading) {
      nextBtn.disabled = isLoading;
      backBtn.disabled = isLoading || current === 0;
      btnArrow.classList.toggle('hidden', isLoading);
      btnSpinner.classList.toggle('hidden', !isLoading);
    }

    function submitBooking() {
      clearError();
      setLoading(true);

      var formData = new FormData(form);
      formData.append('action', 'oracle_booking_submit');
      formData.append('nonce', oracleBooking.nonce);

      fetch(oracleBooking.ajax_url, {
        method: 'POST',
        credentials: 'same-origin',
        body: formData
      })
        .then(function (res) { return res.json(); })
        .then(function (json) {
          setLoading(false);
          if (json.success) {
            showSuccess(json.data.reference);
            form.reset();
            current = 0;
            renderStep();
          } else {
            showError((json.data && json.data.message) || 'Something went wrong. Please try again.');
          }
        })
        .catch(function () {
          setLoading(false);
          showError('Network error. Please check your connection and try again.');
        });
    }

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      if (!validateStep(current)) return;

      if (current < lastStep) {
        current++;
        renderStep();
      } else {
        submitBooking();
      }
    });

    function showSuccess(reference) {
      successRef.textContent = reference ? 'Reference: ' + reference : '';
      overlay.classList.remove('hidden');
      requestAnimationFrame(function () { overlay.classList.add('ob-show'); });

      clearTimeout(autoCloseTimer);
      autoCloseTimer = setTimeout(hideSuccess, 3000);
    }

    function hideSuccess() {
      clearTimeout(autoCloseTimer);
      overlay.classList.remove('ob-show');
      setTimeout(function () { overlay.classList.add('hidden'); }, 250);
    }

    successClose.addEventListener('click', hideSuccess);
    overlay.addEventListener('click', function (e) {
      if (e.target === overlay) hideSuccess();
    });

    renderStep();
  });
})();
