/* Paper-specific SEASON picker for the WordPress block editor. */
(function (wp, config) {
  'use strict';

  if (!wp || !wp.hooks || !wp.element || !wp.components || !wp.data || !config) return;
  var el = wp.element.createElement;
  var terms = Array.isArray(config.terms) ? config.terms : [];
  var categoryMap = config.paperCategories || {};
  var paperLabels = config.paperLabels || {};
  var legacySourceIds = ids(config.legacyTermIds);

  function ids(value) {
    return Array.isArray(value) ? value.map(Number).filter(function (id) { return id > 0; }) : [];
  }

  function SeasonPicker() {
    var state = wp.data.useSelect(function (select) {
      var editor = select('core/editor');
      return {
        categories: editor.getEditedPostAttribute('categories'),
        seasons: editor.getEditedPostAttribute('season')
      };
    }, []);
    var actions = wp.data.useDispatch('core/editor');
    if (!Array.isArray(state.categories) || !Array.isArray(state.seasons)) {
      return el('p', null, 'SEASONを読み込み中…');
    }
    var papers = ids(state.categories).map(function (id) { return categoryMap[id]; }).filter(Boolean);
    var selected = ids(state.seasons);
    var available = terms.filter(function (term) {
      return Array.isArray(term.papers) && term.papers.some(function (paper) { return papers.indexOf(paper) !== -1; });
    });
    var allowedIds = available.map(function (term) { return Number(term.id); });
    var invalid = selected.filter(function (id) {
      // The old links are retained for compatibility, but are not a
      // selectable season for a non-Tomato paper after the migration.
      return allowedIds.indexOf(id) === -1 && legacySourceIds.indexOf(id) === -1;
    });
    var children = [];

    if (!papers.length) {
      children.push(el('p', {key:'choose-paper'}, '新聞カテゴリーを選択してください。'));
    } else if (!available.length) {
      children.push(el('p', {key:'no-terms'}, '対象新聞に登録されたSEASONがありません。'));
    }
    available.forEach(function (term) {
      var id = Number(term.id);
      children.push(el(wp.components.CheckboxControl, {
        key: id,
        label: papers.length > 1
          ? term.name + '（' + (term.papers || []).map(function (paper) {
              return paperLabels[paper] || paper;
            }).join('、') + '）'
          : term.name,
        checked: selected.indexOf(id) !== -1,
        onChange: function (checked) {
          // Re-read editor state at the time of interaction.
          var current = ids(wp.data.select('core/editor').getEditedPostAttribute('season'));
          var next = current.filter(function (value) { return value !== id; });
          if (checked) next.push(id);
          actions.editPost({season: next});
        }
      }));
    });

    // Never silently discard a saved season if an editor changes categories.
    // Give the editor an explicit action to remove incompatible assignments.
    if (invalid.length) {
      var labels = invalid.map(function (id) {
        var match = terms.find(function (term) { return Number(term.id) === id; });
        return match ? match.name : '#' + id;
      });
      children.push(el('div', {key:'invalid', role:'status', style:{padding:'8px', background:'#fcf0c2'}},
        el('p', null, '対象外の選択済みSEASON：' + labels.join('、') + '。必要に応じて解除してください。'),
        el(wp.components.Button, {
          variant: 'secondary',
          onClick: function () {
            var current = ids(wp.data.select('core/editor').getEditedPostAttribute('season'));
            actions.editPost({season: current.filter(function (id) { return invalid.indexOf(id) === -1; })});
          }
        }, '対象外SEASONの選択を解除')
      ));
    }
    if (config.masterUrl) {
      children.push(el('p', {key:'master'}, el('a', {
        href: config.masterUrl, target:'_blank', rel:'noopener noreferrer'
      }, 'SEASONマスタを編集'), '（設定変更後は投稿編集画面を再読み込み）'));
    }
    return el('div', {className:'tomato-paper-season-picker'}, children);
  }

  wp.hooks.addFilter('editor.PostTaxonomyType', 'tomato/paper-seasons', function (Original) {
    return function (props) {
      return props.slug === 'season' ? el(SeasonPicker) : el(Original, props);
    };
  });
})(window.wp, window.tomatoPaperSeasons);
