function axisNowPicker(container, rows, values, name, onChange) {
  var previous = container.find('select');
  if (previous.hasClass('select2-hidden-accessible')) previous.select2('destroy');
  var select = $('<select multiple class="form-control">').appendTo(container.empty());
  if (name) select.attr('name', name);
  var names = new Map(rows.map(function(row) { return [String(row.uuid), row.name || row.uuid]; }));
  // Preserve order, including saved options no longer offered by the account.
  new Set(values.concat(Array.from(names.keys()))).forEach(function(uuid) {
    select.append(new Option(names.get(uuid) || uuid, uuid, false, values.indexOf(uuid) !== -1));
  });
  select.select2({width:'100%', language:'zh-CN', dropdownParent:container.closest('.modal'), placeholder:'搜索或选择，可多选', closeOnSelect:false});
  if (onChange) select.on('change',onChange);
}
