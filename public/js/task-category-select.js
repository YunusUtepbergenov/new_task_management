/**
 * Search for the task category selects. Every typed word must appear in a subcategory's name or
 * in its category's name, so typing a category's name lists all its subcategories, and more
 * words narrow the list down: "сми рассылка", "1.3", "доклад руководства".
 */
window.taskCategoryMatcher = function (params, data) {
    const words = (params.term || '').toLowerCase().split(/\s+/).filter(Boolean);

    if (words.length === 0) {
        return data;
    }

    const containsEveryWord = (text) => {
        const lowerText = (text || '').toLowerCase();

        return words.every((word) => lowerText.includes(word));
    };

    if (data.children && data.children.length > 0) {
        if (containsEveryWord(data.text)) {
            return data;
        }

        const children = data.children.filter((child) => containsEveryWord(data.text + ' ' + child.text));

        return children.length > 0 ? Object.assign({}, data, { children: children }) : null;
    }

    return containsEveryWord(data.text) ? data : null;
};

/**
 * The select2 options the task category selects share: the search above, and the class that
 * gives their dropdown the wide list in a smaller font (layout.css).
 */
window.taskCategorySelect2 = {
    matcher: window.taskCategoryMatcher,
    dropdownCssClass: 'task-category-dropdown',
};
